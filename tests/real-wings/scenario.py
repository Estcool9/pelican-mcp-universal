from real import *

with sync_playwright() as p:
    web = Web(p)
    web.permissions()
    agent = web.connect("Real Wings scenario")
    tools = agent.tools()
    names = [t["name"] for t in tools]
    print(names, "schema bytes:", len(json.dumps(tools)))
    check("tool order is stable", names == [t["name"] for t in agent.tools()])
    found = agent.call("discover_capabilities")
    check("discover lists servers", {"Survival SMP", "Creative"} <= {s["name"] for s in found["servers"]}, found)

    opts = agent.call("list_deploy_options", search="test")
    check("deploy options: eggs, nodes, ports", opts["eggs"] and opts["nodes"][0]["free_ports"], opts)
    egg = agent.call("list_deploy_options", egg="Test Game")
    check("egg variables with secrets masked", [v["default"] for v in egg["variables"] if v["name"] == "RCON_PASSWORD"] == ["[redacted]"], egg)
    missing = agent.call("create_server", name="x", egg="nope", memory_mb=512, cpu_percent=100, disk_mb=1024)
    check("unknown egg refused", "No egg matches" in missing.get("_error", ""), missing)

    name = "Scenario " + time.strftime("%H%M%S")
    args = dict(name=name, egg="Test Game", memory_mb=1024, cpu_percent=100, disk_mb=2048, variables={"GAME_VERSION": "2.5"})
    asked = agent.call("create_server", **args)
    check("create asks first", asked.get("approval_required") and asked["preview"]["create_server"] == name, asked)
    web.decide(asked["approval_id"])
    other = agent.call("create_server", approval_id=asked["approval_id"], **dict(args, memory_mb=2048))
    check("changed parameters invalidate the approval", "different operation" in other.get("_error", ""), other)
    made = agent.call("create_server", approval_id=asked["approval_id"], **args)
    check("server created", "created" in made, made)
    sid = made["created"]
    info = wait(lambda: (lambda i: i if i.get("install") == "installed" else None)(agent.call("get_server", server=sid)), 180)
    check("installation finished on Wings", info, agent.call("get_server", server=sid))
    log = agent.call("get_console", server=sid, source="install")
    check("install log readable", any("Installation done" in l for l in log.get("lines", [])), log)

    # A fault on purpose: the EULA is not accepted.
    started = agent.change(web, "power_server", server=sid, action="start")
    check("start sent, state reported", started.get("sent") == "start" and "state" in started, started)
    diag = wait(lambda: (lambda d: d if any("EULA" in f["problem"] for f in d.get("findings", [])) else None)(agent.call("diagnose_server", server=sid)), 60)
    check("diagnosis finds the EULA fault", diag, agent.call("diagnose_server", server=sid))

    root = agent.call("list_files", server=sid)
    check("list files", "eula.txt" in [e["name"] for e in root.get("entries", [])], root)
    search = agent.call("list_files", server=sid, search="config")
    check("search files", any(m["path"].endswith("config.yml") for m in search.get("matches", [])), search)
    props = agent.call("read_file", server=sid, path="server.properties")
    check("read with secrets masked", "view-distance=12" in props.get("content", "") and "hunter2-rcon-pw" not in json.dumps(props), props)
    ask = agent.call("edit_file", server=sid, path="server.properties", edits=[{"find": "white-list=false", "replace": "white-list=true"}, {"find": "view-distance=12", "replace": "view-distance=10"}])
    check("edit shows a diff first", "+view-distance=10" in ask.get("preview", {}).get("diff", "") and "hunter2" not in json.dumps(ask), ask)
    check("nothing written before approval", "view-distance=12" in agent.call("read_file", server=sid, path="server.properties")["content"])
    web.page.goto(BASE + "/admin/ai-agents"); web.page.wait_for_load_state("networkidle")
    web.page.screenshot(path="/home/claude/clean/diff-page.png")
    web.decide(ask["approval_id"])
    done = agent.call("edit_file", server=sid, path="server.properties", edits=[{"find": "white-list=false", "replace": "white-list=true"}, {"find": "view-distance=12", "replace": "view-distance=10"}], approval_id=ask["approval_id"])
    check("edit applied and verified", done.get("verified") is True and done.get("previous_version"), done)
    old = agent.call("read_file", server=sid, path=done.get("previous_version", "x"))
    check("previous version recoverable", "view-distance=12" in old.get("content", ""), old)

    fixed = agent.change(web, "edit_file", server=sid, path="eula.txt", edits=[{"find": "eula=false", "replace": "eula=true"}])
    check("fix applied", fixed.get("verified") is True, fixed)
    agent.change(web, "power_server", server=sid, action="start")
    running = wait(lambda: agent.call("get_server", server=sid).get("state") == "running", 90)
    check("server runs after the fix", running, agent.call("diagnose_server", server=sid))
    said = agent.change(web, "send_console_command", server=sid, command="say hello from MCP")
    check("command output returned", any("[CHAT] hello from MCP" in l for l in said.get("output", [])), said)
    con = agent.call("get_console", server=sid, lines=20)
    check("console masks secrets", con.get("lines") and "hunter2-rcon-pw" not in json.dumps(con), con)

    new = agent.change(web, "edit_file", server=sid, path="notes/todo.txt", content="one\ntwo\n")
    check("create a file", new.get("verified") is True, new)
    moved = agent.change(web, "rename_file", server=sid, path="notes/todo.txt", to="notes/done.txt")
    check("rename a file", moved.get("verified") is True, moved)
    gone = agent.change(web, "delete_file", server=sid, path="notes/done.txt")
    check("delete goes to the trash", gone.get("recover_from", "").startswith("/.mcp-trash/") and gone["_preview"]["delete"] == "/notes/done.txt", gone)
    back = agent.call("read_file", server=sid, path=gone.get("recover_from", "x"))
    check("trashed file recoverable", back.get("content") == "one\ntwo\n", back)
    purged = agent.change(web, "delete_file", server=sid, path=gone["recover_from"])
    check("deleting from the trash is permanent", purged.get("permanent") and purged.get("verified"), purged)

    for bad in ["../../etc/passwd", "a/../../b", "..\\x"]:
        out = agent.call("read_file", server=sid, path=bad)
        check("traversal refused: " + bad, "_error" in out, out)
    etc = agent.call("read_file", server=sid, path="/etc/passwd")
    check("host files unreachable", "root:x" not in json.dumps(etc), etc)
    volume = "/home/claude/clean/wings/data/volumes/" + next(d for d in os.listdir("/home/claude/clean/wings/data/volumes") if d.startswith(sid))
    os.symlink("/etc/passwd", volume + "/link.txt"); os.symlink("/etc", volume + "/linkdir")
    for path in ["link.txt", "linkdir/passwd"]:
        out = agent.call("read_file", server=sid, path=path)
        check("symlink not followed out: " + path, "_error" in out and "root:x" not in json.dumps(out), out)
    write = agent.call("edit_file", server=sid, path="linkdir/mcp-escape.txt", content="x")
    if "approval_id" in write:
        web.decide(write["approval_id"])
        write = agent.call("edit_file", server=sid, path="linkdir/mcp-escape.txt", content="x", approval_id=write["approval_id"])
    check("symlink write stays inside", not os.path.exists("/etc/mcp-escape.txt"), write)
    os.unlink(volume + "/link.txt"); os.unlink(volume + "/linkdir")

    renamed = agent.change(web, "update_server", server=sid, name=name + " renamed", description="made by a test", variables={"GAME_VERSION": "3.0"})
    check("name, description and variable changed", renamed.get("name", "").endswith("renamed") and agent.call("get_server", server=sid)["variables"]["GAME_VERSION"] == "3.0", renamed)
    limits = agent.change(web, "set_server_limits", server=sid, memory_mb=1536, cpu_percent=150)
    check("limits changed", limits.get("limits", {}).get("memory_mb") == 1536 and limits["limits"]["disk_mb"] == 2048, limits)

    stale = agent.call("edit_file", server=sid, path="eula.txt", content="eula=true\n#1\n")
    web.decide(stale["approval_id"])
    with open(volume + "/eula.txt", "a") as f:
        f.write("#changed meanwhile\n")
    out = agent.call("edit_file", server=sid, path="eula.txt", content="eula=true\n#1\n", approval_id=stale["approval_id"])
    check("file changed since approval: refused", "changed since" in out.get("_error", ""), out)

    refused = agent.call("power_server", server=sid, action="kill")
    web.decide(refused["approval_id"], "deny")
    out = agent.call("power_server", server=sid, action="kill", approval_id=refused["approval_id"])
    check("denied approval does nothing", "denied" in out.get("_error", ""), out)
    stopped = agent.change(web, "power_server", server=sid, action="stop")
    check("stop", stopped.get("state") == "offline", stopped)
    out = agent.call("send_console_command", server=sid, command="say x")
    if "approval_id" in out:
        web.decide(out["approval_id"]); out = agent.call("send_console_command", server=sid, command="say x", approval_id=out["approval_id"])
    check("no command to a stopped server", "must be running" in out.get("_error", ""), out)

    agent.change(web, "create_backup", server=sid, name="scenario")
    check("backup succeeded", wait(lambda: any(b["successful"] for b in agent.call("list_backups", server=sid).get("backups", [])), 60))

    agent.change(web, "update_server", server=sid, variables={"GAME_VERSION": "broken"})
    again = agent.change(web, "reinstall_server", server=sid)
    check("reinstall started", again.get("reinstall_started"), again)
    failed_install = wait(lambda: agent.call("get_server", server=sid).get("install", "").endswith("failed"), 180)
    check("failed installation is reported", failed_install, agent.call("get_server", server=sid))
    diag = agent.call("diagnose_server", server=sid)
    check("failed installation is diagnosed", any("installation failed" in f["problem"] for f in diag.get("findings", [])) and "Failed to download" in json.dumps(diag), diag)

    # Wings down: clear errors, no success claimed.
    os.kill(int(os.environ['WINGS_PID']), signal.SIGSTOP)
    try:
        down = agent.call("diagnose_server", server=sid)
        check("Wings silence is diagnosed", any("Wings" in f["problem"] for f in down.get("findings", [])), down)
        out = agent.call("read_file", server=sid, path="eula.txt")
        out = agent.call("get_console", server=sid)
        check("Wings silence: clear error", "Wings" in out.get("_error", ""), out)
    finally:
        os.kill(int(os.environ['WINGS_PID']), signal.SIGCONT)

    dele = agent.call("delete_server", server=sid)
    check("delete asks and names the server", dele.get("preview", {}).get("delete_server", "").endswith("renamed"), dele)
    web.decide(dele["approval_id"])
    out = agent.call("delete_server", server=sid, approval_id=dele["approval_id"])
    check("server deleted", "deleted" in out, out)
    check("gone from the list and from Wings", sid not in json.dumps(agent.call("discover_capabilities")) and not os.path.exists(volume))

    web.page.goto(BASE + "/admin/ai-agents"); web.page.wait_for_load_state("networkidle")
    check("history lists the operations", "core-delete" in web.page.inner_text("body"))
    web.page.once("dialog", lambda d: d.accept())
    web.page.get_by_role("button", name="Revoke").first.click(); web.page.wait_for_timeout(1000)
    if web.page.locator(".fi-modal-window:visible").count():
        web.page.locator(".fi-modal-window:visible button", has_text="Confirm").click()
    web.page.wait_for_timeout(2000)
    check("revocation is immediate", agent.rpc("tools/list")[0] == 401)

print(f"\n{len(passed)} passed, {len(failed)} failed", failed)
