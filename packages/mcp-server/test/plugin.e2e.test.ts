// The plugin alone: MCP and OAuth served by the Panel, no Node server, no API key. Official SDK clients,
// one per protocol era. Needs the seeded Panel of tests/e2e.
import { afterAll, beforeAll, expect, test } from "bun:test";
import { execFileSync, spawn, type ChildProcess } from "node:child_process";
import { readFileSync, rmSync, writeFileSync } from "node:fs";
import { Client, StreamableHTTPClientTransport } from "@modelcontextprotocol/client";
import { Client as LegacyClient } from "@modelcontextprotocol/sdk/client/index.js";
import { StreamableHTTPClientTransport as LegacyTransport } from "@modelcontextprotocol/sdk/client/streamableHttp.js";
import { startFakes } from "../../../tests/e2e/fakes.ts";

const PANEL_DIR = process.env["E2E_PANEL"]!;
const PHP = process.env["PHP"] ?? "php";
const URL_ = "http://127.0.0.1:8391";
const REDIRECT = "http://127.0.0.1:9999/callback";
const settings = `${PANEL_DIR}/storage/app/mcp-bridge-settings.json`;
const enable = (enabled: boolean, actions: string[]) => writeFileSync(settings, JSON.stringify({ enabled, actions }));

let panel: ChildProcess;
let fakes: ReturnType<typeof startFakes>;

/** A person in a browser: cookies and CSRF token. */
async function browser(name?: string) {
  const jar = new Map<string, string>();
  const go = async (path: string, init: RequestInit = {}) => {
    const res = await fetch(new URL(path, URL_), { ...init, redirect: "manual", headers: { ...(init.headers ?? {}), cookie: [...jar].map(([k, v]) => `${k}=${v}`).join("; ") } });
    for (const c of res.headers.getSetCookie()) {
      const [pair] = c.split(";");
      const at = pair!.indexOf("=");
      jar.set(pair!.slice(0, at), pair!.slice(at + 1));
    }
    return res;
  };
  const post = (path: string, body: URLSearchParams, csrf = true) => {
    const xsrf: Record<string, string> = csrf ? { "x-xsrf-token": decodeURIComponent(jar.get("XSRF-TOKEN") ?? "") } : {};
    return go(path, { method: "POST", headers: { "content-type": "application/x-www-form-urlencoded", ...xsrf }, body });
  };
  if (name) await go(`/__test/login/${name}`);

  /** Opens the consent page and submits it. Returns where the browser is sent back to. */
  const consent = async (authorize: URL, servers: (names: Map<string, string>) => string[], actions: (offered: string[]) => string[], decision = "allow") => {
    const page = await go(authorize.href);
    expect(page.status).toBe(200);
    const html = await page.text();
    const names = new Map([...html.matchAll(/name="servers\[\]" value="([^"]+)"> <span>([^<]+)</g)].map((m) => [m[2]!, m[1]!]));
    const offered = [...html.matchAll(/name="actions\[\]" value="([^"]+)"/g)].map((m) => m[1]!);
    const form = new URLSearchParams({ request: html.match(/name="request" value="([^"]+)"/)![1]!, decision });
    for (const s of servers(names)) s === "*" ? form.append("all_servers", "1") : form.append("servers[]", s);
    for (const a of actions(offered)) form.append("actions[]", a);
    const res = await post("/mcp-bridge/authorize", form);
    expect(res.status).toBe(302);
    return { back: new URL(res.headers.get("location")!), names, offered };
  };
  const approve = async (id: string, decision = "approve") => {
    await go("/mcp-bridge/approvals");
    expect((await post(`/mcp-bridge/approvals/${id}`, new URLSearchParams({ decision }))).status).toBe(302);
  };
  return { go, post, consent, approve };
}

/** What an SDK needs to register, open the browser and keep its tokens. */
function provider() {
  const state: any = { authorize: undefined as URL | undefined, tokens: undefined, client: undefined, verifier: "" };
  state.provider = {
    redirectUrl: REDIRECT,
    clientMetadata: { client_name: "SDK client", redirect_uris: [REDIRECT], grant_types: ["authorization_code", "refresh_token"], response_types: ["code"], token_endpoint_auth_method: "none" },
    clientInformation: () => state.client,
    saveClientInformation: (c: any) => void (state.client = c),
    tokens: () => state.tokens,
    saveTokens: (t: any) => void (state.tokens = t),
    redirectToAuthorization: (url: URL) => void (state.authorize = url),
    saveCodeVerifier: (v: string) => void (state.verifier = v),
    codeVerifier: () => state.verifier,
  };
  return state;
}

const text = (result: any) => {
  const raw: string = result.content[0].text;
  let data: any = raw;
  try {
    data = JSON.parse(raw);
  } catch {}
  return { error: !!result.isError, raw, data };
};

const rpc = (token: string | undefined, body: unknown, headers: Record<string, string> = {}) =>
  fetch(`${URL_}/mcp-bridge/mcp`, { method: "POST", headers: { "content-type": "application/json", accept: "application/json, text/event-stream", ...(token ? { authorization: `Bearer ${token}` } : {}), ...headers }, body: JSON.stringify(body) });
const ping = { jsonrpc: "2.0", id: 1, method: "tools/list", params: {} };

/** Official SDK flow for one era: 401, discovery, registration, consent in a browser, code exchange, connect. */
async function connect(kind: "legacy" | "modern", user: string, servers: string[], actions: (offered: string[]) => string[]) {
  const auth = provider();
  const make = () => {
    const client: any = kind === "modern" ? new Client({ name: "modern", version: "1" }, { versionNegotiation: { mode: { pin: "2026-07-28" } } }) : new LegacyClient({ name: "legacy", version: "1" });
    const Transport: any = kind === "modern" ? StreamableHTTPClientTransport : LegacyTransport;
    return { client, transport: new Transport(new URL(`${URL_}/mcp-bridge/mcp`), { authProvider: auth.provider }) };
  };
  const first = make();
  await first.client.connect(first.transport).catch(() => {});
  expect(auth.authorize, "the SDK should ask for a browser sign in").toBeDefined();
  expect(auth.authorize.searchParams.get("code_challenge_method")).toBe("S256");
  expect(auth.authorize.searchParams.get("resource")).toBe(`${URL_}/mcp-bridge/mcp`);
  const web = await browser(user);
  const { back, names, offered } = await web.consent(auth.authorize, (all) => servers.map((s) => (s === "*" ? s : all.get(s)!)), actions);
  expect(back.searchParams.get("iss")).toBe(`${URL_}/mcp-bridge`);
  await first.transport.finishAuth(kind === "modern" ? back.searchParams : back.searchParams.get("code")!);
  const second = make();
  await second.client.connect(second.transport);
  const call = async (name: string, args: Record<string, unknown> = {}) => text(await second.client.callTool({ name, arguments: args }));
  const tools = async (): Promise<string[]> => (await second.client.listTools(undefined, kind === "modern" ? { cacheMode: "bypass" } : undefined)).tools.map((t: any) => t.name);
  return { client: second.client, call, tools, auth, web, names, offered };
}

beforeAll(async () => {
  fakes = startFakes(8390);
  execFileSync(PHP, ["artisan", "cache:clear"], { cwd: PANEL_DIR, stdio: "pipe" });
  rmSync(settings, { force: true });
  panel = spawn(PHP, ["artisan", "serve", "--port=8391", "--no-reload"], { cwd: PANEL_DIR, env: { ...process.env, PHP_CLI_SERVER_WORKERS: "4" }, stdio: "ignore", detached: true });
  for (let i = 0; !(await fetch(`${URL_}/up`).then((r) => r.ok, () => false)); i++) {
    if (i > 100) throw new Error("panel did not start");
    await Bun.sleep(200);
  }
});

afterAll(() => {
  rmSync(settings, { force: true });
  process.kill(-panel.pid!);
  fakes.stop(true);
});

test("closed until the administrator enables it", async () => {
  expect((await rpc(undefined, ping)).status).toBe(403);
  enable(true, []);
  const res = await rpc(undefined, ping);
  expect(res.status).toBe(401);
  expect(res.headers.get("www-authenticate")).toContain(`resource_metadata="${URL_}/.well-known/oauth-protected-resource/mcp-bridge/mcp"`);
  expect((await rpc("nope", ping)).status).toBe(401);
  expect((await rpc("nope", ping, { origin: "http://evil.example" })).status).toBe(403);
  expect((await fetch(`${URL_}/mcp-bridge/mcp`)).status).toBe(405);
  // The Panel's own MCP server gets /mcp: the plugin must not answer there.
  expect((await fetch(`${URL_}/mcp`, { method: "POST" })).status).toBe(404);
});

test("the settings page renders for a user and for an administrator", async () => {
  for (const [user, admin] of [["owner", false], ["boss", true]] as const) {
    const res = await (await browser(user)).go("/ai-agents");
    expect(res.status).toBe(200);
    const html = await res.text();
    expect(html).toContain(`${URL_}/mcp-bridge/mcp`);
    expect(html.includes("Permissions (administrator)")).toBe(admin);
  }
});

test("registration and authorization refuse what they must", async () => {
  const register = (redirect_uris: string[]) => fetch(`${URL_}/mcp-bridge/register`, { method: "POST", headers: { "content-type": "application/json" }, body: JSON.stringify({ redirect_uris }) });
  for (const bad of ["http://evil.example/cb", "javascript:alert(1)", "https://a.example/#x"]) expect((await register([bad])).status, bad).toBe(400);
  const { client_id } = (await (await register([REDIRECT])).json()) as any;
  const query = { client_id, redirect_uri: REDIRECT, response_type: "code", code_challenge: "a".repeat(43), code_challenge_method: "S256" };
  const web = await browser("owner");
  for (const change of [{ redirect_uri: "https://evil.example/cb" }, { code_challenge_method: "plain" }, { resource: "https://other.example/mcp" }, { client_id: "x" }]) {
    const res = await web.go(`/mcp-bridge/authorize?${new URLSearchParams({ ...query, ...change } as Record<string, string>)}`);
    expect(res.status, JSON.stringify(change)).toBe(400);
  }
  // Not signed in: the Panel login first. No CSRF token: nothing is granted.
  expect((await (await browser()).go(`/mcp-bridge/authorize?${new URLSearchParams(query)}`)).headers.get("location")).toContain("/login");
  expect((await web.post("/mcp-bridge/authorize", new URLSearchParams({ request: "x", decision: "allow" }), false)).status).toBe(419);
});

for (const kind of ["legacy", "modern"] as const) {
  test(`${kind} SDK: sign in, read, approve a change once, revoke`, async () => {
    enable(true, ["core.backup_create", "modrinth.install"]);
    const agent = await connect(kind, "owner", ["alpha"], (offered) => offered.filter((a) => !["core.stop", "core.kill"].includes(a)));
    // Only the user's own server is offered, and only the changes the administrator enabled.
    expect([...agent.names.keys()]).toEqual(["alpha"]);
    expect(agent.offered).toContain("core.backup_create");
    expect(agent.offered).not.toContain("core.stop");
    expect(agent.client.getNegotiatedProtocolVersion?.() ?? "2025-11-25").toBe(kind === "modern" ? "2026-07-28" : "2025-11-25");

    expect(await agent.tools()).toEqual(expect.arrayContaining(["discover_capabilities", "get_server", "diagnose_server", "read_file", "create_backup", "modrinth_read", "modrinth_change"]));
    const found = (await agent.call("discover_capabilities")).data;
    expect(found.servers.map((s: any) => s.name)).toEqual(["alpha"]);
    const server = found.servers[0].id;
    expect((await agent.call("get_server", { server })).data.state).toBe("offline");
    expect((await agent.call("modrinth_read", { action: "search", server, params: { query: "essentials" } })).data.results[0].title).toBe("Essentials");
    expect((await agent.call("get_server", { server: "ffffffff" })).error).toBe(true);
    await expect(agent.call("power_server", { action: "stop", server })).rejects.toThrow("Unknown tool");

    const change = { server, name: `from-${kind}` };
    const asked = await agent.call("create_backup", change);
    expect(asked.data.approval_required, asked.raw).toBe(true);
    const approval_id = asked.data.approval_id;
    expect((await agent.call("create_backup", { ...change, approval_id })).raw).toContain("pending");
    await agent.web.approve(approval_id);
    expect((await agent.call("create_backup", { ...change, name: "other", approval_id })).raw).toContain("different operation");
    const done = await agent.call("create_backup", { ...change, approval_id });
    // The seeded server has no backup host on the fake node: the Panel's own refusal is fine, reuse is not.
    expect(done.raw).not.toContain("pending");
    expect((await agent.call("create_backup", { ...change, approval_id })).raw).toContain("not found or expired");

    const denied = await agent.call("create_backup", change);
    await agent.web.approve(denied.data.approval_id, "deny");
    expect((await agent.call("create_backup", { ...change, approval_id: denied.data.approval_id })).raw).toContain("denied");

    // An approval expires with its cache entry, even once granted.
    const late = await agent.call("create_backup", change);
    expect(Date.parse(late.data.expires_at) - Date.now()).toBeGreaterThan(8 * 60_000);
    expect(Date.parse(late.data.expires_at) - Date.now()).toBeLessThanOrEqual(10 * 60_000);
    await agent.web.approve(late.data.approval_id);
    execFileSync(PHP, ["artisan", "tinker", "--execute", `$k='mcp-bridge:approval:${late.data.approval_id}'; Cache::put($k, Cache::get($k), now()->addSecond()); sleep(2);`], { cwd: PANEL_DIR, stdio: "pipe" });
    expect((await agent.call("create_backup", { ...change, approval_id: late.data.approval_id })).raw).toContain("not found or expired");

    // Left pending: revoking below must remove it from the Panel page.
    const orphan = (await agent.call("create_backup", change)).data.approval_id;

    // The administrator withdraws the action: it disappears on the next request.
    enable(true, []);
    expect(await agent.tools()).not.toContain("create_backup");

    // Refresh rotates; the old refresh token stops working.
    const old = agent.auth.tokens;
    const refresh = () => fetch(`${URL_}/mcp-bridge/token`, { method: "POST", body: new URLSearchParams({ grant_type: "refresh_token", refresh_token: old.refresh_token, client_id: agent.auth.client.client_id }) });
    const rotated = (await (await refresh()).json()) as any;
    expect((await rpc(rotated.access_token, ping)).status).toBe(200);
    expect((await rpc(old.access_token, ping)).status).toBe(401);
    expect((await refresh()).status).toBe(400);

    await fetch(`${URL_}/mcp-bridge/revoke`, { method: "POST", body: new URLSearchParams({ token: rotated.access_token }) });
    expect((await rpc(rotated.access_token, ping)).status).toBe(401);
    expect(await (await agent.web.go("/ai-agents")).text()).not.toContain(orphan);
  });
}

test("an app given all servers also gets the ones created later, one given a list does not", async () => {
  enable(true, []);
  const all = await connect("modern", "owner", ["*"], (offered) => offered);
  const listed = await connect("modern", "owner", ["alpha"], (offered) => offered);
  const names = async (agent: typeof all) => (await agent.call("discover_capabilities")).data.servers.map((s: any) => s.name);
  const tinker = (code: string) => execFileSync(PHP, ["artisan", "tinker", "--execute", code], { cwd: PANEL_DIR, stdio: "pipe" });
  expect(await names(all)).toEqual(["alpha"]);
  tinker(`$n = App\\Models\\Server::where('name', 'alpha')->first()->replicate(); $n->forceFill(['name' => 'later', 'uuid' => (string) Illuminate\\Support\\Str::uuid(), 'uuid_short' => 'aaaa1111', 'allocation_id' => null, 'external_id' => null])->saveQuietly();`);
  try {
    expect(await names(all)).toEqual(["alpha", "later"]);
    expect(await names(listed)).toEqual(["alpha"]);
    // Checked on every call, not only in the list.
    expect((await all.call("get_server", { server: "aaaa1111" })).error).toBeFalsy();
    expect((await listed.call("get_server", { server: "aaaa1111" })).error).toBe(true);
    expect(await (await all.web.go("/ai-agents")).text()).toContain("all, including new ones");
    // "All" never goes beyond what the user can reach in the Panel.
    tinker(`App\\Models\\Server::where('name', 'later')->update(['owner_id' => App\\Models\\User::where('username', '!=', 'owner')->value('id')]);`);
    expect(await names(all)).toEqual(["alpha"]);
    expect((await all.call("get_server", { server: "aaaa1111" })).error).toBe(true);
    tinker(`auth()->login(App\\Models\\User::where('username', 'owner')->first()); (new Estcool9\\McpBridge\\Filament\\Pages\\AiAgents)->revokeAll();`);
    for (const agent of [all, listed]) expect((await rpc(agent.auth.tokens.access_token, { jsonrpc: "2.0", id: 1, method: "ping" })).status).toBe(401);
  } finally {
    tinker(`App\\Models\\Server::where('name', 'later')->delete();`);
    // Registration is rate limited per address: give the later tests their budget back.
    execFileSync(PHP, ["artisan", "cache:clear"], { cwd: PANEL_DIR, stdio: "pipe" });
  }
});

test("denying on the consent page grants nothing", async () => {
  const res = await fetch(`${URL_}/mcp-bridge/register`, { method: "POST", headers: { "content-type": "application/json" }, body: JSON.stringify({ redirect_uris: [REDIRECT] }) });
  const { client_id } = (await res.json()) as any;
  const url = new URL(`${URL_}/mcp-bridge/authorize?${new URLSearchParams({ client_id, redirect_uri: REDIRECT, response_type: "code", code_challenge: "a".repeat(43), code_challenge_method: "S256", state: "s1" })}`);
  const { back } = await (await browser("owner")).consent(url, () => [], () => ["core.status"], "deny");
  expect(back.searchParams.get("error")).toBe("access_denied");
  expect(back.searchParams.get("state")).toBe("s1");
  expect(back.searchParams.has("code")).toBe(false);
  // Everything unticked ("Disable all") then Authorize: nothing is granted either.
  const nothing = await (await browser("owner")).consent(url, () => [], () => []);
  expect(nothing.back.searchParams.get("error")).toBe("access_denied");
  expect(nothing.back.searchParams.get("code")).toBeNull();
});

test("modern protocol rules", async () => {
  enable(true, []);
  const agent = await connect("modern", "owner", ["alpha"], () => ["core.status"]);
  const token = agent.auth.tokens.access_token;
  const meta = { "io.modelcontextprotocol/protocolVersion": "2026-07-28", "io.modelcontextprotocol/clientCapabilities": {} };
  const body = (method: string, extra = {}, m: any = meta) => ({ jsonrpc: "2.0", id: 1, method, params: { _meta: m, ...extra } });
  const head = (method: string, name?: string, version = "2026-07-28") => ({ "mcp-protocol-version": version, "mcp-method": method, ...(name ? { "mcp-name": name } : {}) });
  const code = async (r: Response) => [r.status, ((await r.json()) as any).error?.code];
  expect(await code(await rpc(token, body("tools/list"), head("tools/call")))).toEqual([400, -32020]);
  expect(await code(await rpc(token, body("tools/call", { name: "get_server" }), head("tools/call", "other")))).toEqual([400, -32020]);
  const future = { ...meta, "io.modelcontextprotocol/protocolVersion": "2030-01-01" };
  expect(await code(await rpc(token, body("tools/list", {}, future), head("tools/list", undefined, "2030-01-01")))).toEqual([400, -32022]);
  expect(await code(await rpc(token, body("resources/list"), head("resources/list")))).toEqual([404, -32601]);
  expect((await rpc(token, { jsonrpc: "2.0", method: "notifications/initialized" })).status).toBe(202);

  // A password change ends the connection.
  execFileSync(PHP, ["artisan", "tinker", "--execute", "App\\Models\\User::where('username','owner')->first()->update(['password' => bcrypt('fake-example-not-a-secret')]);"], { cwd: PANEL_DIR, stdio: "pipe" });
  expect((await rpc(token, ping)).status).toBe(401);
});

test("files and console: diff, approval, backup, trash, categories, confinement", async () => {
  enable(true, ["core.file_write", "core.file_rename", "core.file_delete", "core.command"]);
  const seed = async (path: string, content: string) => {
    const uuid = execFileSync(PHP, ["artisan", "tinker", "--execute", "echo App\\Models\\Server::where('name','alpha')->value('uuid');"], { cwd: PANEL_DIR }).toString().trim();
    await fetch(`http://127.0.0.1:8390/api/servers/${uuid}/files/write?file=${encodeURIComponent(path)}`, { method: "POST", body: content });
  };
  await seed("server.properties", "white-list=false\nrcon.password=fake-example-not-a-secret\nview-distance=12\n");
  await seed("key.pem", "secret");
  const agent = await connect("modern", "owner", ["alpha"], (offered) => offered);
  const server = (await agent.call("discover_capabilities")).data.servers[0].id;
  const approved = async (name: string, args: Record<string, unknown>) => {
    const asked = await agent.call(name, args);
    expect(asked.data.approval_required, asked.raw).toBe(true);
    await agent.web.approve(asked.data.approval_id);
    return { asked, done: await agent.call(name, { ...args, approval_id: asked.data.approval_id }) };
  };

  const read = await agent.call("read_file", { server, path: "server.properties" });
  expect(read.data.content).toContain("view-distance=12");
  expect(read.raw).not.toContain("fake-example-not-a-secret");
  for (const path of ["../x", "a/../../etc/passwd", "key.pem"]) expect((await agent.call("read_file", { server, path })).error, path).toBe(true);

  const edit = { server, path: "server.properties", edits: [{ find: "view-distance=12", replace: "view-distance=10" }] };
  const { asked, done } = await approved("edit_file", edit);
  expect(asked.data.preview.diff).toContain("+view-distance=10");
  expect(asked.raw).not.toContain("fake-example-not-a-secret");
  expect(done.data.verified, done.raw).toBe(true);
  expect((await agent.call("read_file", { server, path: done.data.previous_version })).data.content).toContain("view-distance=12");

  // A long file is paged on whole lines, and the human gets the whole diff, not the agent's short copy.
  await seed("big.txt", Array.from({ length: 400 }, (_, i) => `line ${i + 1} ${"x".repeat(100)}`).join("\n"));
  const first = (await agent.call("read_file", { server, path: "big.txt", lines: 400 })).data;
  expect(first.content.split("\n").at(-1)).toStartWith(`line ${first.next_line - 1} `);
  const long = await agent.call("edit_file", { server, path: "big.txt", content: Array.from({ length: 80 }, (_, i) => `new ${i} ${"y".repeat(100)}`).join("\n") + "\nEND-OF-CHANGE" });
  expect(long.data.preview.diff).toContain("cut here");
  expect(await (await agent.web.go("/ai-agents")).text()).toContain("END-OF-CHANGE");

  // Masked content written back would destroy the secret.
  expect((await agent.call("edit_file", { server, path: "other.txt", content: "password=[redacted]" })).raw).toContain("destroy");

  const gone = (await approved("delete_file", { server, path: "server.properties" })).done.data;
  expect(gone.recover_from).toStartWith("/.mcp-trash/");
  expect((await agent.call("read_file", { server, path: "server.properties" })).error).toBe(true);
  expect((await approved("rename_file", { server, path: gone.recover_from, to: "server.properties" })).done.data.verified).toBe(true);

  const diagnosis = await agent.call("diagnose_server", { server });
  expect(diagnosis.data.findings.map((f: any) => f.problem).join(" ")).toContain("EULA");
  expect(diagnosis.raw).not.toContain("fake-console-value-not-a-secret");
  expect((await agent.call("send_console_command", { server, command: "say a\nstop" })).error).toBe(true);

  // The administrator turns a read category off: gone on the next request.
  writeFileSync(settings, JSON.stringify({ enabled: true, actions: [], blocked: ["core.read"] }));
  const tools = await agent.tools();
  expect(tools).not.toContain("read_file");
  expect(tools).not.toContain("edit_file");
  expect(tools).toContain("list_files");
});

test("lost Panel permissions and disabled plugins apply on the next call", async () => {
  enable(true, ["core.backup_create", "modrinth.install"]);
  const agent = await connect("modern", "guest", ["alpha"], () => ["core.status", "core.backup_create", "modrinth.search", "modrinth.install"]);
  // The subuser may read files, not create them or backups.
  expect(await agent.tools()).toEqual(["discover_capabilities", "get_server", "modrinth_read"]);
  const tinker = (code: string) => execFileSync(PHP, ["artisan", "tinker", "--execute", code], { cwd: PANEL_DIR, stdio: "pipe" });
  const guestSub = "App\\Models\\Subuser::where('user_id', App\\Models\\User::where('username','guest')->value('id'))";
  tinker(`${guestSub}->update(['permissions' => ['websocket.connect']]);`);
  expect(await agent.tools()).toEqual(["discover_capabilities", "get_server"]);

  execFileSync(PHP, ["artisan", "p:plugin:disable", "minecraft-modrinth"], { cwd: PANEL_DIR, stdio: "pipe" });
  const plugins = (await agent.call("discover_capabilities")).data.plugins;
  expect(plugins.find((p: any) => p.id === "modrinth")).toEqual({ id: "modrinth", status: "disabled" });
  tinker("app(App\\Services\\Helpers\\PluginService::class)->enablePlugin(App\\Models\\Plugin::find('minecraft-modrinth'));");

  tinker(`${guestSub}->delete();`);
  expect((await agent.call("discover_capabilities")).data.servers).toEqual([]);
  expect(await agent.tools()).toEqual(["discover_capabilities"]);
  // Restores the seed for the suites that run after this one.
  tinker("App\\Models\\Subuser::forceCreate(['user_id' => App\\Models\\User::where('username','guest')->value('id'), 'server_id' => App\\Models\\Server::where('name','alpha')->value('id'), 'permissions' => ['websocket.connect', 'file.read', 'file.read-content']]);");
});

test("the Panel's two-factor requirement also guards the consent page", async () => {
  enable(true, []);
  // Registration is rate limited per address, and this suite registers often.
  execFileSync(PHP, ["artisan", "cache:clear"], { cwd: PANEL_DIR, stdio: "pipe" });
  const res = await fetch(`${URL_}/mcp-bridge/register`, { method: "POST", headers: { "content-type": "application/json" }, body: JSON.stringify({ redirect_uris: [REDIRECT] }) });
  const { client_id } = (await res.json()) as any;
  const query = new URLSearchParams({ client_id, redirect_uri: REDIRECT, response_type: "code", code_challenge: "a".repeat(43), code_challenge_method: "S256" });
  const web = await browser("owner");
  const env = `${PANEL_DIR}/.env`;
  const before = readFileSync(env, "utf8");
  writeFileSync(env, `${before.trimEnd()}\nAPP_2FA_REQUIRED=2\nPANEL_2FA_REQUIRED=2\n`);
  try {
    const page = await web.go(`/mcp-bridge/authorize?${query}`);
    expect(page.status).toBe(302);
    expect(page.headers.get("location")).not.toContain(REDIRECT);
  } finally {
    writeFileSync(env, before);
  }
});
