import { createHash, randomBytes } from "node:crypto";
import { readFileSync, writeFileSync } from "node:fs";

export interface Config {
  url: string;
  clientKey: string;
  /** Set when paired with MCP Bridge: its own credential, no Pelican API key. */
  paired: boolean;
  applicationKey?: string;
  write: boolean;
  timeoutMs: number;
  transport: "stdio" | "http";
  authToken?: string;
  host: string;
  port: number;
  allowedOrigins: string[];
}

/** The credential is generated here and stays in this file; only its fingerprint goes to the Panel. */
export function readCredential(path: string): string {
  try {
    writeFileSync(path, `mcpb_${randomBytes(32).toString("hex")}\n`, { mode: 0o600, flag: "wx" });
  } catch (error) {
    if ((error as NodeJS.ErrnoException).code !== "EEXIST") throw error;
  }
  const value = readFileSync(path, "utf8").trim();
  if (!/^mcpb_[a-f0-9]{64}$/.test(value)) throw new Error("PELICAN_BRIDGE_CREDENTIAL does not hold a bridge credential.");
  return value;
}

export const fingerprint = (credential: string) => createHash("sha256").update(credential).digest("hex");

export function loadConfig(env: Record<string, string | undefined> = process.env): Config {
  const get = (name: string) => env[name]?.trim() || undefined;
  const url = get("PELICAN_URL")?.replace(/\/+$/, "");
  if (!url || !/^https?:\/\/[^\s?#]+$/.test(url)) throw new Error("PELICAN_URL must be the http(s) address of your Panel.");
  const credential = get("PELICAN_BRIDGE_CREDENTIAL");
  if (credential && (get("PELICAN_CLIENT_API_KEY") || get("PELICAN_APPLICATION_API_KEY"))) throw new Error("Use either PELICAN_BRIDGE_CREDENTIAL or Pelican API keys, not both.");
  const clientKey = credential ? readCredential(credential) : get("PELICAN_CLIENT_API_KEY");
  if (!clientKey) throw new Error("Set PELICAN_BRIDGE_CREDENTIAL (paired with MCP Bridge) or PELICAN_CLIENT_API_KEY.");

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
    paired: !!credential,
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
