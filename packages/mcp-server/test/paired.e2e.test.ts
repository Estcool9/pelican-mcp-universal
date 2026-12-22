// Paired mode: no Pelican API key. Runs before e2e.test.ts on the same seeded Panel.
import { afterAll, beforeAll, expect, test } from "bun:test";
import { execFileSync, spawn, type ChildProcess } from "node:child_process";
import { readFileSync, rmSync, statSync } from "node:fs";
import { Client } from "@modelcontextprotocol/sdk/client/index.js";
import { StdioClientTransport } from "@modelcontextprotocol/sdk/client/stdio.js";
import { startFakes } from "../../../tests/e2e/fakes.ts";

const PANEL_DIR = process.env["E2E_PANEL"]!;
const PHP = process.env["PHP"] ?? "php";
const URL_ = "http://127.0.0.1:8391";
const MCP = `${import.meta.dir}/../src/index.ts`;
const keys = JSON.parse(readFileSync(process.env["E2E_KEYS"]!, "utf8"));
const file = `/tmp/e2e-agent-${process.pid}`;
const env = { PATH: process.env["PATH"]!, PELICAN_URL: URL_, PELICAN_MODE: "write", PELICAN_BRIDGE_CREDENTIAL: file };
const artisan = (...args: string[]) => execFileSync(PHP, ["artisan", ...args], { cwd: PANEL_DIR, stdio: "pipe" });
const headers = () => ({ authorization: `Bearer ${readFileSync(file, "utf8").trim()}`, accept: "application/json", "content-type": "application/json" });
const status = (path: string, init: RequestInit = {}) => fetch(URL_ + path, { redirect: "manual", ...init, headers: headers() }).then((r) => r.status);
const install = { server: keys.alpha, action: "install", params: { project_id: "AABBCCDD" } };

let panel: ChildProcess;
let fakes: ReturnType<typeof startFakes>;
const agent = new Client({ name: "agent", version: "1" });

async function call(name: string, args: Record<string, unknown> = {}) {
  const result: any = await agent.callTool({ name, arguments: args });
  const text: string = result.content[0].text;
  let data: any = text;
  try {
    data = JSON.parse(text);
  } catch {}
  return { error: !!result.isError, text, data };
}

/** The paired user approves in a browser session. */
async function approveInBrowser(id: string) {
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
  await go("/__test/login/owner");
  await go("/mcp-bridge/approvals");
  const res = await go(`/mcp-bridge/approvals/${id}`, { method: "POST", headers: { "content-type": "application/x-www-form-urlencoded", "x-xsrf-token": decodeURIComponent(jar.get("XSRF-TOKEN") ?? "") }, body: new URLSearchParams({ decision: "approve" }) });
  expect(res.status).toBe(302);
}

beforeAll(async () => {
  fakes = startFakes(8390);
  artisan("cache:clear");
  panel = spawn(PHP, ["artisan", "serve", "--port=8391", "--no-reload"], { cwd: PANEL_DIR, env: { ...process.env, PHP_CLI_SERVER_WORKERS: "4" }, stdio: "ignore", detached: true });
  for (let i = 0; !(await fetch(`${URL_}/up`).then((r) => r.ok, () => false)); i++) {
    if (i > 100) throw new Error("panel did not start");
    await Bun.sleep(200);
  }
  rmSync(file, { force: true });
  const fingerprint = execFileSync("bun", [MCP, "pair"], { env }).toString().trim();
  expect(fingerprint).toMatch(/^[a-f0-9]{64}$/);
  expect(statSync(file).mode & 0o777).toBe(0o600);
  expect(await status("/api/mcp-bridge")).toBe(401);
  artisan("mcp-bridge:pair", fingerprint, "--user=owner");
  await agent.connect(new StdioClientTransport({ command: "bun", args: [MCP], env, stderr: "ignore" }));
});

afterAll(async () => {
  await agent.close();
  rmSync(file, { force: true });
  process.kill(-panel.pid!);
  fakes.stop(true);
});

test("has no core tool and only sees its user's servers", async () => {
  const tools = (await agent.listTools()).tools.map((t) => t.name);
  for (const name of ["server_power", "server_command", "server_file_change", "server_backup_create", "server_files_read"]) expect(tools).not.toContain(name);
  expect(tools).toContain("modrinth_change");
  const names = (await call("server_list")).data.servers.map((s: any) => s.name);
  expect(names).toContain("alpha");
  expect(names).not.toContain("bravo");
  expect((await call("modrinth_read", { server: keys.bravo, action: "installed" })).error).toBe(true);
});

test("the credential opens nothing but the bridge", async () => {
  expect(await status("/api/mcp-bridge")).toBe(200);
  for (const path of ["/api/client", "/api/application/servers", "/api/client/mcp-bridge", `/api/client/servers/${keys.alpha}/files/list?directory=/`]) {
    expect(await status(path), path).toBe(401);
  }
  expect(await status(`/api/client/servers/${keys.alpha}/files/write?file=x`, { method: "POST", body: "x" })).toBe(401);
  expect([404, 405]).toContain(await status("/api/mcp-bridge/approvals", { method: "POST", body: "{}" }));
});

test("a change needs the human, the credential cannot approve", async () => {
  const first = await call("modrinth_change", install);
  expect(first.data.approval_required, first.text).toBe(true);
  const approval_id = first.data.approval_id;
  expect([302, 401, 419]).toContain(await status(`/mcp-bridge/approvals/${approval_id}`, { method: "POST", body: JSON.stringify({ decision: "approve" }) }));
  expect((await call("modrinth_change", { ...install, approval_id })).text).toContain("pending");
  await approveInBrowser(approval_id);
  expect((await call("modrinth_change", { ...install, approval_id })).data).toMatchObject({ installed: "Essentials" });
});

test("revocation is immediate", async () => {
  artisan("mcp-bridge:unpair", "mcp");
  expect(await status("/api/mcp-bridge")).toBe(401);
  expect((await call("server_list")).error).toBe(true);
});
