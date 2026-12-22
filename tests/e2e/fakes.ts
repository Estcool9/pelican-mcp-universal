// Stand-ins for Wings, Modrinth and Cloudflare. State is in memory; /__log and /__reset are for the tests.
const files = new Map<string, string>(); // "<server>:<path>" -> content
let log: { method: string; path: string; body: string }[] = [];
const records = new Map<string, unknown>();
const consoles = new Map<string, string[]>();

const version = (id: string, number: string, date: string, loaders = ["paper"]) => ({
  id, project_id: "AABBCCDD", version_number: number, version_type: "release", date_published: date,
  loaders, game_versions: ["1.21.1"], dependencies: [{ project_id: "DEPDEP11", dependency_type: "required" }],
  files: [{ primary: true, filename: `essentials-${number}.jar`, url: `https://cdn.modrinth.com/data/AABBCCDD/versions/${id}/essentials-${number}.jar` }],
});
export const catalogue = {
  versions: [version("v1old", "1.0.0", "2026-01-01T00:00:00Z"), version("vfabric", "9.9.9", "2026-09-01T00:00:00Z", ["fabric"])],
};
const project = { id: "AABBCCDD", slug: "essentials", title: "Essentials", project_type: "plugin", description: "Test project", downloads: 5 };
const norm = (p: string) => p.replace(/^\/+/, "").replace(/\/+/g, "/");
const json = (data: unknown, status = 200) => Response.json(data, { status });
const cf = (result: unknown) => json({ success: true, errors: [], result });

export function startFakes(port = 8390) {
  return Bun.serve({
    port,
    hostname: "127.0.0.1",
    async fetch(req) {
      const url = new URL(req.url);
      const path = url.pathname;
      const body = req.method === "GET" ? "" : await req.text();
      if (path === "/__log") return json({ log, files: Object.fromEntries(files) });
      if (path === "/__reset") return (log = []), json({});
      if (path === "/__publish") return catalogue.versions.unshift(version("v2new", "2.0.0", "2026-06-01T00:00:00Z")), json({});
      log.push({ method: req.method, path: path + url.search, body });

      if (path.startsWith("/modrinth/v2/")) {
        const p = path.slice("/modrinth/v2/".length);
        if (p === "tag/game_version") return json([{ version: "1.21.1", version_type: "release" }]);
        if (p === "tag/loader") return json([{ name: "paper", supported_project_types: ["plugin", "mod"], icon: "" }]);
        if (p === "search") return json({ total_hits: 1, hits: [{ ...project, project_id: project.id }] });
        if (p === "projects") return json(JSON.parse(url.searchParams.get("ids") ?? "[]").some((i: string) => [project.id, project.slug].includes(i)) ? [project] : []);
        if (/^project\/[^/]+\/version$/.test(p)) {
          const loaders: string[] = JSON.parse(url.searchParams.get("loaders") ?? "[]");
          return json(catalogue.versions.filter((v) => v.loaders.some((l) => loaders.includes(l))));
        }
      }

      if (path.startsWith("/cloudflare/client/v4/zones")) {
        if (path.endsWith("/zones")) return cf([{ id: "zone1" }]);
        const id = path.split("/dns_records/")[1];
        if (req.method === "GET") return cf([]);
        if (req.method === "DELETE") return records.delete(id!), cf({ id });
        const record = JSON.parse(body);
        if (record.name.startsWith("boom")) return json({ success: false, errors: [{ message: `bad token ${req.headers.get("authorization")?.slice(7)}` }] }, 400);
        const newId = id ?? `rec${records.size + 1}`;
        records.set(newId, record);
        return cf({ id: newId });
      }

      const m = path.match(/^\/api\/servers(?:\/([^/]+))?(\/.*)?$/);
      if (m) {
        const [, uuid, rest = ""] = m;
        const key = (p: string) => `${uuid}:${norm(p)}`;
        if (!uuid) return new Response(null, { status: 204 });
        if (rest === "" && req.method === "GET") return json({ state: "offline", is_suspended: false, utilization: { state: "offline", memory_bytes: 0, cpu_absolute: 0, disk_bytes: 0, uptime: 0, network: { rx_bytes: 0, tx_bytes: 0 } } });
        if (rest === "/files/list-directory") {
          const dir = norm(url.searchParams.get("directory") ?? "");
          const prefix = `${uuid}:${dir ? dir.replace(/\/$/, "") + "/" : ""}`;
          const found = new Map<string, { size: number; directory: boolean }>();
          for (const [k, content] of files) {
            if (!k.startsWith(prefix)) continue;
            const [name, ...deeper] = k.slice(prefix.length).split("/");
            found.set(name!, deeper.length ? { size: 4096, directory: true } : { size: content.length, directory: false });
          }
          return json([...found].map(([name, e]) => ({ name, size: e.size, file: !e.directory, directory: e.directory, symlink: false, mode: "-rw-r--r--", mode_bits: "0644", mime: "text/plain", created: "2026-01-01T00:00:00Z", modified: "2026-01-01T00:00:00Z" })));
        }
        if (rest === "/files/contents") {
          const content = files.get(key(url.searchParams.get("file") ?? ""));
          return content === undefined ? json({ error: "not found" }, 404) : new Response(content);
        }
        if (rest === "/logs") return json({ data: consoles.get(uuid) ?? ["[INFO] Starting", "[ERROR] You need to agree to the EULA in order to run the server.", "rcon.password=hunter2-console"] });
        if (rest === "/commands") consoles.set(uuid, [...(consoles.get(uuid) ?? []), `> ${JSON.parse(body).commands[0]}`]);
        if (rest === "/files/rename") {
          const { root, files: moves } = JSON.parse(body);
          for (const { from, to } of moves) {
            const source = key(`${root}/${from}`);
            files.set(key(`${root}/${to}`), files.get(source)!);
            files.delete(source);
          }
        }
        if (rest === "/files/write") files.set(key(url.searchParams.get("file") ?? ""), body);
        if (rest === "/files/pull") {
          const { root, file_name } = JSON.parse(body);
          files.set(key(`${root}/${file_name}`), "jar");
        }
        if (rest === "/files/delete") {
          const { root, files: names } = JSON.parse(body);
          for (const name of names) files.delete(key(`${root}/${name}`));
        }
        return new Response(null, { status: 204 });
      }
      return json({ error: "unknown fake route" }, 404);
    },
  });
}

if (import.meta.main) startFakes(Number(process.env["FAKE_PORT"] ?? 8390));
