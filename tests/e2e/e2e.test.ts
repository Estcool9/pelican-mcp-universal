import { afterAll, beforeAll, describe, expect, test } from "bun:test";
import { execFileSync, spawn, type ChildProcess } from "node:child_process";
import { readFileSync, writeFileSync } from "node:fs";
import { Client } from "@modelcontextprotocol/sdk/client/index.js";
import { StdioClientTransport } from "@modelcontextprotocol/sdk/client/stdio.js";
import { StreamableHTTPClientTransport } from "@modelcontextprotocol/sdk/client/streamableHttp.js";
import { ElicitRequestSchema } from "@modelcontextprotocol/sdk/types.js";
import { startFakes } from "./fakes.ts";

const PANEL_DIR = process.env["E2E_PANEL"]!;
const PHP = process.env["PHP"] ?? "php";
const URL_ = "http://127.0.0.1:8391";
const MCP = `${import.meta.dir}/../../packages/mcp-server/src/index.ts`;
const keys = JSON.parse(readFileSync(process.env["E2E_KEYS"]!, "utf8"));
const alpha: string = keys.alpha;

let panel: ChildProcess;
let fakes: ReturnType<typeof startFakes>;
const clients: Client[] = [];

const artisan = (...args: string[]) => execFileSync(PHP, ["artisan", ...args], { cwd: PANEL_DIR, stdio: "pipe" });
const fakeState = async () => (await fetch("http://127.0.0.1:8390/__log")).json() as Promise<{ log: any[]; files: Record<string, string> }>;
const env = (key: string, extra: Record<string, string> = {}) => ({ PATH: process.env["PATH"]!, PELICAN_URL: URL_, PELICAN_CLIENT_API_KEY: key, PELICAN_MODE: "write", ...extra });

async function connect(key: string, extra: Record<string, string> = {}, elicit?: boolean) {
  const client = new Client({ name: "e2e", version: "1" }, { capabilities: elicit === undefined ? {} : { elicitation: {} } });
  if (elicit !== undefined) client.setRequestHandler(ElicitRequestSchema, async () => ({ action: "accept", content: { confirm: elicit } }));
  await client.connect(new StdioClientTransport({ command: "bun", args: [MCP], env: env(key, extra), stderr: "ignore" }));
  clients.push(client);
  const call = async (name: string, args: Record<string, unknown> = {}) => {
    const result: any = await client.callTool({ name, arguments: args });
    const text: string = result.content[0].text;
    let data: any = text;
    try {
      data = JSON.parse(text);
    } catch {}
    return { error: !!result.isError, text, data };
  };
  const tools = async () => (await client.listTools()).tools.map((t) => t.name);
  return { client, call, tools };
}
type Session = Awaited<ReturnType<typeof connect>>;

/** A human in a browser: session cookie + CSRF token, never the API key. */
async function browser(name: string) {
  const jar = new Map<string, string>();
  const go = async (path: string, init: RequestInit = {}) => {
    const res = await fetch(URL_ + path, { ...init, redirect: "manual", headers: { ...(init.headers ?? {}), cookie: [...jar].map(([k, v]) => `${k}=${v}`).join("; ") } });
    for (const c of res.headers.getSetCookie()) {
      const [pair] = c.split(";");
      const at = pair!.indexOf("=");
      jar.set(pair!.slice(0, at), pair!.slice(at + 1));
    }
    return res;
  };
  await go(`/__test/login/${name}`);
  return {
    page: async () => (await go("/mcp-bridge/approvals")).text(),
    decide: async (id: string, decision = "approve", csrf = true) => {
      await go("/mcp-bridge/approvals");
      // Same token the page form carries, also available when this user's list is empty.
      const xsrf: Record<string, string> = csrf ? { "x-xsrf-token": decodeURIComponent(jar.get("XSRF-TOKEN") ?? "") } : {};
      return go(`/mcp-bridge/approvals/${id}`, { method: "POST", headers: { "content-type": "application/x-www-form-urlencoded", ...xsrf }, body: new URLSearchParams({ decision }) });
    },
  };
}

/** Request, have the human approve, repeat. Returns the final result. */
async function approve(session: Session, human: Awaited<ReturnType<typeof browser>>, tool: string, args: Record<string, unknown>) {
  const first = await session.call(tool, args);
  expect(first.data.approval_required, first.text).toBe(true);
  expect((await human.decide(first.data.approval_id)).status).toBe(302);
  return session.call(tool, { ...args, approval_id: first.data.approval_id });
}

let owner: Session, guest: Session, admin: Session, reader: Session;
let ownerWeb: Awaited<ReturnType<typeof browser>>;

beforeAll(async () => {
  fakes = startFakes(8390);
  artisan("cache:clear");
  panel = spawn(PHP, ["artisan", "serve", "--port=8391", "--no-reload"], { cwd: PANEL_DIR, env: { ...process.env, PHP_CLI_SERVER_WORKERS: "4" }, stdio: "ignore", detached: true });
  for (let i = 0; ; i++) {
    if (await fetch(`${URL_}/up`).then((r) => r.ok, () => false)) break;
    if (i > 100) throw new Error("panel did not start");
    await Bun.sleep(200);
  }
  [owner, guest, admin, reader] = await Promise.all([connect(keys.owner), connect(keys.guest), connect(keys.admin), connect(keys.owner, { PELICAN_MODE: "read" })]);
  ownerWeb = await browser("owner");
});

afterAll(async () => {
  await Promise.all(clients.map((c) => c.close()));
  process.kill(-panel.pid!);
  fakes.stop(true);
});

describe("discovery", () => {
  test("lists the five adapters, hides the full plugin list from non admins", async () => {
    const { data, text } = await owner.call("discover_capabilities");
    expect(data.adapters.map((a: any) => [a.id, a.status])).toEqual([["modrinth", "ready"], ["egg_selector", "ready"], ["register", "ready"], ["subdomains", "ready"], ["user_servers", "ready"]]);
    expect(data.plugins).toContain("administrators");
    expect(text.length).toBeLessThan(3000);
    const full = await admin.call("discover_capabilities");
    expect(full.data.plugins.length).toBeGreaterThanOrEqual(6);
  });

  test("read mode exposes no tool that changes anything", async () => {
    const { tools } = await reader.client.listTools();
    expect(tools.filter((t) => !t.annotations?.readOnlyHint)).toEqual([]);
    expect(tools.map((t) => t.name)).toContain("modrinth_read");
  });

  test("actions reflect server permissions and administrator policy", async () => {
    const forGuest = await guest.call("plugin_capabilities", { plugin: "minecraft-modrinth", server: alpha });
    const allowed = Object.fromEntries(forGuest.data.actions.map((a: any) => [a.name, a.allowed]));
    expect(allowed).toMatchObject({ search: true, install: false, remove: false });
    const subs = await owner.call("plugin_capabilities", { plugin: "subdomains", server: alpha });
    expect(subs.data.actions.find((a: any) => a.name === "update").allowed).toBe(false);
    expect((await owner.call("plugin_inspect", { plugin: "nope" })).data.status).toContain("absent");
  });
});

describe("servers are isolated between users", () => {
  test("no access to someone else's server", async () => {
    for (const [tool, args] of [["server_inspect", {}], ["modrinth_read", { action: "installed" }], ["server_command", { command: "op me" }]] as const) {
      const r = await owner.call(tool, { server: keys.bravo, ...args });
      expect(r.error, r.text).toBe(true);
      expect(r.text).toMatch(/404|403/);
    }
    expect((await owner.call("server_list")).data.servers.map((s: any) => s.name)).toEqual(["alpha"]);
  });
});

describe("minecraft modrinth", () => {
  const install = { server: alpha, action: "install", params: { project_id: "AABBCCDD" } };

  test("search and versions follow the server loader and version", async () => {
    const found = await owner.call("modrinth_read", { server: alpha, action: "search", params: { query: "ess" } });
    expect(found.data).toMatchObject({ loader: "paper", minecraft_version: "1.21.1", total: 1 });
    const versions = await owner.call("modrinth_read", { server: alpha, action: "versions", params: { project_id: "AABBCCDD" } });
    expect(versions.data.versions.map((v: any) => v.version_id)).toEqual(["v1old"]);
  });

  test("bad input and incompatible versions are refused", async () => {
    for (const params of [{ project_id: "../etc" }, { project_id: "AABBCCDD", evil: 1 }, { project_id: "AABBCCDD", version_id: "vfabric" }, { project_id: "nothere" }]) {
      expect((await owner.call("modrinth_change", { ...install, params })).error).toBe(true);
    }
  });

  test("a subuser without write permission cannot install", async () => {
    const r = await guest.call("modrinth_change", install);
    expect(r.error).toBe(true);
  });

  test("nothing happens without a human approval, and it is single use and exact", async () => {
    const first = await owner.call("modrinth_change", install);
    expect(first.data).toMatchObject({ approval_required: true, preview: { title: "Essentials", file: "plugins/essentials-1.0.0.jar" } });
    const id = first.data.approval_id;
    expect((await owner.call("modrinth_change", { ...install, approval_id: id })).text).toContain("pending");

    // The API key opens neither the page nor the decision.
    for (const method of ["GET", "POST"]) {
      const res = await fetch(`${URL_}/mcp-bridge/approvals${method === "POST" ? `/${id}` : ""}`, { method, redirect: "manual", headers: { authorization: `Bearer ${keys.owner}` } });
      expect([302, 401, 419]).toContain(res.status);
    }
    expect((await ownerWeb.decide(id, "approve", false)).status).toBe(419);
    expect(await (await browser("guest")).page()).not.toContain("Essentials");
    expect(await ownerWeb.page()).toContain("essentials-1.0.0.jar");
    expect((await (await browser("guest")).decide(id)).status).toBe(404);
    expect((await ownerWeb.decide(id)).status).toBe(302);

    expect((await owner.call("modrinth_change", { ...install, params: { project_id: "essentials" }, approval_id: id })).text).toContain("different operation");
    expect((await guest.call("modrinth_change", { ...install, approval_id: id })).error).toBe(true);
    expect(Object.keys((await fakeState()).files).filter((f) => f.endsWith(".jar"))).toEqual([]);

    const done = await owner.call("modrinth_change", { ...install, approval_id: id });
    expect(done.data, done.text).toMatchObject({ installed: "Essentials", version: "1.0.0" });
    expect((await fakeState()).files[`${alpha}:plugins/essentials-1.0.0.jar`]).toBe("jar");
    expect((await owner.call("modrinth_change", { ...install, approval_id: id })).text).toContain("not found");
  });

  test("a denied request cannot run", async () => {
    const args = { server: alpha, action: "remove", params: { project_id: "AABBCCDD" } };
    const first = await owner.call("modrinth_change", args);
    await ownerWeb.decide(first.data.approval_id, "deny");
    expect((await owner.call("modrinth_change", { ...args, approval_id: first.data.approval_id })).text).toContain("denied");
  });

  test("detects, applies an update and removes", async () => {
    await fetch("http://127.0.0.1:8390/__publish");
    artisan("cache:clear");
    const updates = await owner.call("modrinth_read", { server: alpha, action: "updates" });
    expect(updates.data.updates).toMatchObject([{ installed: "1.0.0", available: "2.0.0" }]);
    const updated = await approve(owner, ownerWeb, "modrinth_change", { server: alpha, action: "update", params: { project_id: "AABBCCDD" } });
    expect(updated.data, updated.text).toMatchObject({ version: "2.0.0" });
    const files = (await fakeState()).files;
    expect(files[`${alpha}:plugins/essentials-2.0.0.jar`]).toBe("jar");
    expect(files[`${alpha}:plugins/essentials-1.0.0.jar`]).toBeUndefined();
    const removed = await approve(owner, ownerWeb, "modrinth_change", { server: alpha, action: "remove", params: { project_id: "AABBCCDD" } });
    expect(removed.data.metadata_updated).toBe(true);
    expect((await owner.call("modrinth_read", { server: alpha, action: "installed" })).data.installed).toEqual([]);
  });
});

describe("subdomains", () => {
  const create = (name: string, record_type = "A") => ({ server: alpha, action: "create", params: { name, domain_id: 1, record_type } });

  test("options, permissions, DNS error without token, create, limit, delete", async () => {
    const options = await owner.call("subdomains_read", { server: alpha, action: "options" });
    expect(options.data).toMatchObject({ limit: 1, used: 0, domains: [{ name: "example.test" }] });
    expect(options.data.domains[0].record_types).toContain("A");
    expect((await guest.call("subdomains_read", { server: alpha, action: "list" })).error).toBe(true);
    expect((await owner.call("subdomains_change", create("x", "AAAA"))).text).toContain("not available");

    const failed = await approve(owner, ownerWeb, "subdomains_change", create("boom"));
    expect(failed.text).toContain("DNS provider error");
    expect(failed.text).not.toContain("cf-test-token");
    const logs = execFileSync("sh", ["-c", "cat storage/logs/*.log 2>/dev/null || true"], { cwd: PANEL_DIR }).toString();
    expect(logs).not.toContain("cf-test-token");
    expect((await owner.call("subdomains_read", { server: alpha, action: "list" })).data.subdomains).toEqual([]);

    const made = await approve(owner, ownerWeb, "subdomains_change", create("play"));
    expect(made.data.created, made.text).toMatchObject({ fqdn: "play.example.test", type: "A", synced: true });
    expect((await owner.call("subdomains_change", create("second"))).text).toContain("limit");
    const gone = await approve(owner, ownerWeb, "subdomains_change", { server: alpha, action: "delete", params: { id: made.data.created.id } });
    expect(gone.data.deleted.fqdn).toBe("play.example.test");
    expect((await fakeState()).log.some((l) => l.method === "DELETE" && l.path.includes("dns_records"))).toBe(true);
  });
});

describe("user creatable servers", () => {
  const spec = { name: "charlie", egg_id: keys.paperEgg, cpu: 100, memory: 1024, disk: 2048 };
  const create = (params: object) => owner.call("user_servers_change", { action: "create", params: { ...spec, ...params } });

  test("shows quota and only allowed eggs; refuses what the form would refuse", async () => {
    const options = await owner.call("user_servers_read", { action: "options", params: { egg_id: keys.paperEgg } });
    expect(options.data.eggs.map((e: any) => e.egg_id)).toEqual([keys.paperEgg]);
    expect(options.data.variables.map((v: any) => v.name)).not.toContain("SERVER_SECRET");
    expect((await create({ egg_id: keys.vanillaEgg })).text).toContain("not allowed");
    expect((await create({ memory: 999999 })).text).toContain("Quota");
    expect((await create({ memory: 0 })).text).toContain("Quota");
    expect((await create({ variables: { SERVER_SECRET: "x" } })).text).toContain("not editable");
    expect((await guest.call("user_servers_read", { action: "options" })).text).toContain("no server creation quota");
  });

  test("creates after approval", async () => {
    const made = await approve(owner, ownerWeb, "user_servers_change", { action: "create", params: spec });
    expect(made.data.created.name, made.text).toBe("charlie");
    expect((await create({ name: "delta" })).text).toContain("Quota");
  });
});

describe("register and egg selector", () => {
  test("report status without changing anything", async () => {
    expect((await owner.call("register_read", { action: "status" })).data.registration_open).toBe(true);
    const egg = await owner.call("egg_selector_read", { server: alpha, action: "info" });
    expect(egg.data).toMatchObject({ egg: { name: "Paper" }, change_supported: false });
    expect(await owner.tools()).not.toContain("egg_selector_change");
  });
});

describe("core operations", () => {
  test("start needs no approval, stop and commands do", async () => {
    expect((await owner.call("server_power", { server: alpha, signal: "start" })).data).toEqual({ sent: "start" });
    const stopped = await approve(owner, ownerWeb, "server_power", { server: alpha, signal: "stop" });
    expect(stopped.data, stopped.text).toEqual({ sent: "stop" });
    const said = await approve(owner, ownerWeb, "server_command", { server: alpha, command: "say hi" });
    expect(said.data).toEqual({ sent: "say hi" });
    const forged = await owner.call("server_command", { server: alpha, command: "op x", approval_id: "00000000-0000-4000-8000-000000000000" });
    expect(forged.error).toBe(true);
    expect((await fakeState()).log.filter((l) => l.body.includes("op x"))).toEqual([]);
  });

  test("files: approval to write, secrets masked, traversal refused", async () => {
    const content = "motd=hi\nrcon.password=topsecret123\n";
    const written = await approve(owner, ownerWeb, "server_file_change", { server: alpha, action: "write", path: "server.properties", content });
    expect(written.data, written.text).toEqual({ written: "server.properties" });
    const read = await owner.call("server_files_read", { server: alpha, action: "read", path: "server.properties" });
    expect(read.text).toContain("rcon.password=[redacted]");
    expect(read.text).not.toContain("topsecret123");
    expect((await owner.call("server_file_change", { server: alpha, action: "write", path: "server.properties", content: read.data })).text).toContain("destroy");
    expect((await owner.call("server_files_read", { server: alpha, action: "read", path: "../../etc/passwd" })).error).toBe(true);
    const full = await owner.call("server_inspect", { server: alpha, detail: "full" });
    expect(full.text).not.toContain("rcon-s3cret");
    expect(full.text).not.toContain("hunter2-secret");
    const listed = await owner.call("server_files_read", { server: alpha, action: "list", path: "/" });
    expect(listed.data.files.map((f: any) => f.name)).toContain("server.properties");
  });

  test("the approval is audited", async () => {
    const out = execFileSync("sqlite3", [`${PANEL_DIR}/database/e2e.sqlite`, "select event from activity_logs where event like 'mcp-bridge:%'"]).toString();
    expect(out).toContain("mcp-bridge:modrinth-install");
    expect(out).toContain("mcp-bridge:core-command");
  });
});

describe("http transport", () => {
  const token = "t".repeat(40);
  let proc: ChildProcess;
  beforeAll(async () => {
    proc = spawn("bun", [MCP], { env: env(keys.owner, { PELICAN_MODE: "read", MCP_TRANSPORT: "http", MCP_AUTH_TOKEN: token, MCP_PORT: "8392" }), stdio: "ignore" });
    for (let i = 0; i < 50 && !(await fetch("http://127.0.0.1:8392/healthz").then((r) => r.ok, () => false)); i++) await Bun.sleep(100);
  });
  afterAll(() => void proc.kill());

  test("requires the token, rejects foreign origins and large bodies, serves tools", async () => {
    const post = (headers: Record<string, string>, body = "{}") => fetch("http://127.0.0.1:8392/mcp", { method: "POST", headers: { "content-type": "application/json", ...headers }, body }).then((r) => r.status);
    expect(await post({})).toBe(401);
    expect(await post({ authorization: "Bearer wrong" })).toBe(401);
    expect(await post({ authorization: `Bearer ${token}`, origin: "https://evil.test" })).toBe(403);
    expect(await post({ authorization: `Bearer ${token}` }, "x".repeat(300_000))).toBe(413);
    const client = new Client({ name: "http", version: "1" });
    await client.connect(new StreamableHTTPClientTransport(new URL("http://127.0.0.1:8392/mcp"), { requestInit: { headers: { authorization: `Bearer ${token}` } } }));
    expect((await client.listTools()).tools.length).toBeGreaterThan(8);
    await client.close();
  });
});

// Order matters below: these change which plugins are installed.
describe("degraded plugins", () => {
  const manifest = (id: string) => `${PANEL_DIR}/plugins/${id}/plugin.json`;
  const patch = (id: string, change: (json: any) => void) => {
    const json = JSON.parse(readFileSync(manifest(id), "utf8"));
    change(json);
    writeFileSync(manifest(id), JSON.stringify(json, null, 4));
  };
  const statuses = async () => {
    const s = await connect(keys.owner);
    const { data } = await s.call("discover_capabilities");
    return { s, status: Object.fromEntries(data.adapters.map((a: any) => [a.id, a.status])) };
  };

  test("disabled, untested, too old and absent are reported and blocked", async () => {
    artisan("p:plugin:disable", "subdomains");
    patch("user-creatable-servers", (j) => (j.version = "9.0.0"));
    patch("register", (j) => (j.version = "0.1.0"));
    artisan("p:plugin:uninstall", "egg-selector", "--no-interaction");
    const { s, status } = await statuses();
    expect(status).toMatchObject({ subdomains: "disabled", user_servers: "untested", register: "incompatible", egg_selector: "absent", modrinth: "ready" });
    const tools = await s.tools();
    expect(tools).not.toContain("subdomains_read");
    expect(tools).not.toContain("register_read");
    expect(tools).not.toContain("user_servers_change");
    expect(tools).toContain("user_servers_read");
    // A client that connected earlier is refused by the Panel itself.
    expect((await owner.call("subdomains_read", { server: alpha, action: "list" })).text).toContain("disabled");
    expect((await owner.call("user_servers_change", { action: "create", params: { name: "e", egg_id: keys.paperEgg, cpu: 1, memory: 1, disk: 1 } })).text).toContain("not tested");
  });

  test("without the bridge: core reads work, sensitive changes need the client's own prompt", async () => {
    artisan("p:plugin:disable", "mcp-bridge");
    const plain = await connect(keys.owner);
    expect((await plain.call("discover_capabilities")).data.bridge.unavailable).toContain("not installed");
    expect((await plain.call("server_list")).error).toBe(false);
    expect((await plain.call("server_command", { server: alpha, command: "say a" })).text).toContain("human approval");
    const no = await connect(keys.owner, {}, false);
    expect((await no.call("server_command", { server: alpha, command: "say b" })).text).toContain("did not approve");
    const yes = await connect(keys.owner, {}, true);
    expect((await yes.call("server_command", { server: alpha, command: "say c" })).data).toEqual({ sent: "say c" });
    const bodies = (await fakeState()).log.map((l) => l.body).join();
    expect(bodies).not.toContain("say a");
    expect(bodies).not.toContain("say b");
  });
});
