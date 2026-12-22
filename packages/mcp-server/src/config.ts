export interface Config {
  url: string;
  clientKey: string;
  applicationKey?: string;
  write: boolean;
  timeoutMs: number;
  transport: "stdio" | "http";
  authToken?: string;
  host: string;
  port: number;
  allowedOrigins: string[];
}

export function loadConfig(env: Record<string, string | undefined> = process.env): Config {
  const get = (name: string) => env[name]?.trim() || undefined;
  const url = get("PELICAN_URL")?.replace(/\/+$/, "");
  if (!url || !/^https?:\/\/[^\s?#]+$/.test(url)) throw new Error("PELICAN_URL must be the http(s) address of your Panel.");
  const clientKey = get("PELICAN_CLIENT_API_KEY");
  if (!clientKey) throw new Error("PELICAN_CLIENT_API_KEY is required (Panel > Profile > API Keys).");

  const mode = get("PELICAN_MODE") ?? "read";
  if (mode !== "read" && mode !== "write") throw new Error("PELICAN_MODE must be read or write.");
  const transport = get("MCP_TRANSPORT") ?? "stdio";
  if (transport !== "stdio" && transport !== "http") throw new Error("MCP_TRANSPORT must be stdio or http.");
  const authToken = get("MCP_AUTH_TOKEN");
  if (transport === "http" && (authToken?.length ?? 0) < 32) throw new Error("HTTP transport needs MCP_AUTH_TOKEN with at least 32 characters.");

  const number = (name: string, fallback: number) => {
    const n = Number(get(name) ?? fallback);
    if (!Number.isInteger(n) || n <= 0) throw new Error(`${name} must be a positive integer.`);
    return n;
  };

  return {
    url,
    clientKey,
    applicationKey: get("PELICAN_APPLICATION_API_KEY"),
    write: mode === "write",
    timeoutMs: number("PELICAN_TIMEOUT_MS", 150_000),
    transport,
    authToken,
    host: get("MCP_HOST") ?? "127.0.0.1",
    port: number("MCP_PORT", 3000),
    allowedOrigins: (get("MCP_ALLOWED_ORIGINS") ?? "").split(",").map((s) => s.trim()).filter(Boolean),
  };
}
