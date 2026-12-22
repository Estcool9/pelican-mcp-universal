import { McpServer } from "@modelcontextprotocol/sdk/server/mcp.js";
import { z } from "zod";
import { Api, PelicanError, unwrap } from "./api.ts";
import type { Config } from "./config.ts";
import { HIDDEN, render } from "./redact.ts";

export const VERSION = "0.6.1";

interface Action {
  name: string;
  description: string;
  write: boolean;
  allowed: boolean;
  params: Record<string, { required: boolean; description: string; type: string }>;
}
interface Adapter {
  id: string;
  plugin: string;
  plugin_version: string | null;
  adapter_version: string;
  status: "absent" | "disabled" | "incompatible" | "untested" | "ready";
  scope: "server" | "account";
  actions: Action[];
}
export interface Bridge {
  bridge_version: string;
  panel_version: string;
  plugin_api_version: number;
  write_actions: string;
  approval_url: string;
  adapters: Adapter[];
  plugins: { id: string; name: string; version: string; status: string }[] | null;
}

/** Capabilities of the companion plugin, or why it is unavailable. */
export async function detectBridge(api: Api): Promise<{ bridge?: Bridge; reason?: string }> {
  try {
    const bridge = await api.request("GET", "/mcp-bridge");
    if (!Array.isArray(bridge?.adapters)) return { reason: "The Panel did not answer like an MCP Bridge." };
    return { bridge };
  } catch (error) {
    const e = error as PelicanError;
    return { reason: e.status === 404 ? "MCP Bridge plugin is not installed or enabled on this Panel." : e.message };
  }
}

const server = z.string().regex(/^[a-f0-9]{8}$|^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i, "server identifier or UUID, from server_list");
const path = z.string().min(1).max(500).refine((p) => !p.includes("\0") && !p.split(/[/\\]/).includes(".."), "path must not contain '..'");
const detail = z.enum(["summary", "full"]).default("summary");
const approval = z.string().uuid().optional().describe("Only after the user approved the request in the Panel");

export function createServer(config: Config, found: { bridge?: Bridge; reason?: string }): McpServer {
  const api = new Api(config);
  const { bridge } = found;
  const known = [config.clientKey, config.applicationKey, config.authToken].filter((s): s is string => !!s);
  const mcp = new McpServer(
    { name: "pelican-mcp-universal", version: VERSION },
    { instructions: "Manage a Pelican game server panel. Start with discover_capabilities. Changes that need approval return an approval_url: show it and the preview to the user, wait until they say they approved, then repeat the exact same call with approval_id. You cannot approve yourself." },
  );

  const reply = (value: unknown, isError = false) => ({ content: [{ type: "text" as const, text: render(value, known) }], isError });

  function tool(name: string, description: string, inputSchema: Record<string, z.ZodType>, write: false | "change" | "destructive", run: (args: any) => Promise<unknown>, core = false) {
    if (write && !config.write) return;
    // A paired agent has no Pelican API key: core Panel tools do not exist for it.
    if (core && config.paired) return;
    mcp.registerTool(name, { description, inputSchema, annotations: { readOnlyHint: !write, destructiveHint: write === "destructive", openWorldHint: true } }, (async (args: any) => {
      try {
        return reply(await run(args));
      } catch (error) {
        return reply(error instanceof PelicanError ? error.message : `Failed: ${(error as Error).message}`, true);
      }
    }) as any);
  }

  const serverUuid = async (id: string): Promise<string> => {
    if (!config.paired) return unwrap(await api.request("GET", `/servers/${id}`)).uuid;
    const found = (await api.request("GET", "/mcp-bridge/servers")).servers.find((s: any) => s.id === id || s.uuid === id);
    if (!found) throw new PelicanError(404, "Server not found.");
    return found.uuid;
  };

  /** Gate for sensitive core API calls. Only a human can open it: via the Panel, or the client's own prompt. */
  async function approved(action: string, id: string, params: Record<string, unknown>, approvalId: string | undefined): Promise<true | object> {
    if (bridge) {
      const body = { action, server: await serverUuid(id), params };
      if (!approvalId) return api.request("POST", "/mcp-bridge/approvals", { body });
      await api.request("POST", `/mcp-bridge/approvals/${approvalId}/consume`, { body });
      return true;
    }
    if (mcp.server.getClientCapabilities()?.elicitation) {
      const answer = await mcp.server.elicitInput({ message: `Allow ${action} on server ${id}?\n${JSON.stringify(params).slice(0, 4000)}`, requestedSchema: { type: "object", properties: { confirm: { type: "boolean", title: "Allow this once" } }, required: ["confirm"] } });
      if (answer.action === "accept" && answer.content?.["confirm"] === true) return true;
      throw new Error("The user did not approve this operation.");
    }
    throw new Error(`This operation needs human approval: install MCP Bridge on the Panel, or use an MCP client that supports elicitation. (${found.reason})`);
  }

  // ---- discovery ----
  const adapterSummary = (a: Adapter, full: boolean) => ({
    id: a.id,
    plugin: a.plugin,
    version: a.plugin_version,
    status: a.status,
    ...(full ? { scope: a.scope, adapter_version: a.adapter_version, actions: a.actions } : { actions: a.actions.filter((x) => x.allowed && (config.write || !x.write)).map((x) => x.name) }),
  });

  tool("discover_capabilities", "Panel, mode, plugins and what you can do. Call this first.", { detail }, false, async ({ detail }) => {
    const now = await detectBridge(api);
    const b = now.bridge;
    return {
      mcp_version: VERSION,
      mode: config.write ? "write" : "read",
      apis: { client: !config.paired, application: !!config.applicationKey },
      auth: config.paired ? "bridge pairing" : "API key",
      bridge: b ? { version: b.bridge_version, panel_version: b.panel_version, plugin_api_version: b.plugin_api_version, admin_write_policy: b.write_actions || "none (read-only)", approval_url: b.approval_url } : { unavailable: now.reason },
      adapters: b?.adapters.map((a) => adapterSummary(a, detail === "full")) ?? [],
      plugins: b?.plugins ?? (b ? "visible to Panel administrators only" : []),
      limitations: [
        ...(b ? [] : ["Without the bridge: no plugin features, and Panel version is unknown."]),
        "Server permissions are checked per server: use plugin_capabilities with a server.",
        "Egg changes, modpacks and account registration are not supported.",
        ...(config.paired ? ["Paired mode: plugin actions only. No console, power, file or backup access."] : []),
      ],
    };
  });

  const current = async (id?: string): Promise<Bridge> => {
    if (!bridge) throw new Error(found.reason);
    return api.request("GET", id ? `/mcp-bridge/servers/${await serverUuid(id)}` : "/mcp-bridge");
  };
  const pick = (b: Bridge, plugin: string) => b.adapters.find((a) => a.plugin === plugin || a.id === plugin);

  tool("plugin_list", "Plugins with version and status (all for admins, else supported ones).", {}, false, async () => {
    const b = await current();
    return b.plugins ?? b.adapters.map((a) => ({ id: a.plugin, version: a.plugin_version, status: a.status }));
  });

  tool("plugin_inspect", "One plugin: metadata and adapter support.", { plugin: z.string().max(80) }, false, async ({ plugin }) => {
    const b = await current();
    const info = b.plugins?.find((p) => p.id === plugin);
    const adapter = pick(b, plugin);
    if (!info && !adapter) return { plugin, status: "absent or not visible to this account", adapter: null };
    return { ...info, plugin: adapter?.plugin ?? plugin, status: adapter?.status ?? info?.status, adapter: adapter ? adapterSummary(adapter, false) : "no adapter: not supported" };
  });

  tool("plugin_capabilities", "Actions of one plugin with parameters, checked against your permissions on a server.", { plugin: z.string().max(80), server: server.optional() }, false, async ({ plugin, server }) => {
    const adapter = pick(await current(server), plugin);
    return adapter ? adapterSummary(adapter, true) : { plugin, supported: false };
  });

  // ---- core servers ----
  if (config.paired) {
    tool("server_list", "Servers the paired user can access.", {}, false, async () => api.request("GET", "/mcp-bridge/servers"));
  }

  tool("server_list", "Servers this account can access.", { page: z.number().int().min(1).default(1), search: z.string().max(100).optional() }, false, async ({ page, search }) => {
    const res = await api.request("GET", `?page=${page}&per_page=25${search ? `&filter%5Bname%5D=${encodeURIComponent(search)}` : ""}`);
    return { page, total_pages: res.meta?.pagination?.total_pages, servers: unwrap(res.data).map((s: any) => ({ id: s.identifier, name: s.name, owner: s.server_owner, suspended: s.is_suspended, status: s.status })) };
  }, true);

  tool("server_inspect", "Details and live resource usage of a server.", { server, detail }, false, async ({ server, detail }) => {
    const info = unwrap(await api.request("GET", `/servers/${server}`));
    const resources = await api.request("GET", `/servers/${server}/resources`).then(unwrap, (e: Error) => ({ unavailable: e.message }));
    if (detail === "full") return { ...info, resources };
    return { id: info.identifier, uuid: info.uuid, name: info.name, description: info.description, node: info.node, suspended: info.is_suspended, limits: info.limits, state: resources.current_state ?? resources, usage: resources.resources };
  }, true);

  tool("server_files_read", "List a directory or read a text file. Secrets are masked.", { server, action: z.enum(["list", "read"]), path }, false, async ({ server, action, path }) => {
    if (action === "read") return api.request("GET", `/servers/${server}/files/contents?file=${encodeURIComponent(path)}`);
    const files = unwrap(await api.request("GET", `/servers/${server}/files/list?directory=${encodeURIComponent(path)}`));
    return { total: files.length, files: files.slice(0, 200).map((f: any) => ({ name: f.name, dir: !f.is_file, size: f.size, modified: f.modified_at })) };
  }, true);

  tool("server_backups", "List backups of a server.", { server }, false, async ({ server }) => unwrap((await api.request("GET", `/servers/${server}/backups`)).data), true);

  if (config.applicationKey) {
    tool("admin_overview", "Admin lists (application API).", { kind: z.enum(["servers", "nodes", "users", "eggs"]), page: z.number().int().min(1).default(1) }, false, async ({ kind, page }) => {
      const res = await api.request("GET", `/${kind}?page=${page}&per_page=25`, { application: true });
      const fields: Record<string, string[]> = { servers: ["id", "identifier", "name", "user", "node", "suspended"], nodes: ["id", "name", "memory", "disk", "maintenance_mode"], users: ["id", "username", "root_admin"], eggs: ["id", "name", "tags", "features"] };
      return { page, total_pages: res.meta?.pagination?.total_pages, items: unwrap(res.data).map((i: any) => Object.fromEntries(fields[kind]!.map((f) => [f, i[f]]))) };
    });
  }

  // ---- core changes ----
  tool("server_power", "Start, stop, restart or kill. All but start need approval.", { server, signal: z.enum(["start", "stop", "restart", "kill"]), approval_id: approval }, "destructive", async ({ server, signal, approval_id }) => {
    if (signal !== "start") {
      const gate = await approved("core.power", server, { signal }, approval_id);
      if (gate !== true) return gate;
    }
    await api.request("POST", `/servers/${server}/power`, { body: { signal } });
    return { sent: signal };
  }, true);

  tool("server_command", "Send a console command (needs approval).", { server, command: z.string().min(1).max(1000).refine((c) => !/[\r\n]/.test(c), "one line only"), approval_id: approval }, "destructive", async ({ server, command, approval_id }) => {
    const gate = await approved("core.command", server, { command }, approval_id);
    if (gate !== true) return gate;
    await api.request("POST", `/servers/${server}/command`, { body: { command } });
    return { sent: command };
  }, true);

  tool("server_file_change", "Write or delete one file (needs approval).", { server, action: z.enum(["write", "delete"]), path, content: z.string().max(32_000).optional(), approval_id: approval }, "destructive", async ({ server, action, path, content, approval_id }) => {
    if (action === "write" && content === undefined) throw new Error("content is required to write.");
    if (content?.includes(HIDDEN)) throw new Error(`content contains "${HIDDEN}": writing it would destroy the real secret.`);
    const gate = await approved(`core.file_${action}`, server, action === "write" ? { path, content } : { path }, approval_id);
    if (gate !== true) return gate;
    if (action === "write") await api.request("POST", `/servers/${server}/files/write?file=${encodeURIComponent(path)}`, { raw: content });
    else await api.request("POST", `/servers/${server}/files/delete`, { body: { root: "/", files: [path.replace(/^\/+/, "")] } });
    return { [action === "write" ? "written" : "deleted"]: path };
  }, true);

  tool("server_backup_create", "Create a backup.", { server, name: z.string().max(100).optional() }, "change", async ({ server, name }) => unwrap(await api.request("POST", `/servers/${server}/backups`, { body: name ? { name } : {} })), true);

  // ---- plugin adapters: tools come from the bridge manifest ----
  for (const adapter of bridge?.adapters ?? []) {
    for (const write of [false, true]) {
      const actions = adapter.actions.filter((a) => a.write === write && a.allowed);
      if (!actions.length) continue;
      const help = actions.map((a) => `${a.name}(${Object.entries(a.params ?? {}).map(([k, p]) => k + (p.required ? "" : "?")).join(", ")}): ${a.description}`).join("; ");
      tool(
        `${adapter.id}_${write ? "change" : "read"}`,
        `${adapter.plugin} plugin${write ? " changes, each approved by the user" : ""}. ${help}`,
        {
          action: z.enum(actions.map((a) => a.name) as [string, ...string[]]),
          ...(adapter.scope === "server" ? { server } : {}),
          params: z.record(z.string(), z.unknown()).default({}),
          ...(write ? { approval_id: approval } : {}),
        },
        write ? "destructive" : false,
        async ({ action, server, params, approval_id }) => {
          const base = server ? `/mcp-bridge/servers/${await serverUuid(server)}` : "/mcp-bridge";
          return api.request("POST", `${base}/run`, { body: { adapter: adapter.id, action, params, approval_id } });
        },
      );
    }
  }

  return mcp;
}
