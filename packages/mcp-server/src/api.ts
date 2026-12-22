// HTTP client adapted from NYSebizo/pelican-mcp (MIT, Copyright (c) 2026 AJXD2).
import type { Config } from "./config.ts";

export class PelicanError extends Error {
  constructor(readonly status: number, message: string) {
    super(message);
  }
}

const HINTS: Record<number, string> = {
  401: "The API key was rejected.",
  403: "Not allowed for this account or disabled by the Panel administrator.",
  409: "Conflict: check the message, or the server is busy.",
  429: "Rate limited. Wait and retry.",
};

/** Strips the Panel's `{ object, attributes, relationships }` envelope. */
export function unwrap(value: unknown): any {
  if (Array.isArray(value)) return value.map(unwrap);
  if (!value || typeof value !== "object") return value;
  const obj = value as Record<string, any>;
  if (obj["object"] === "null_resource") return null;
  if (obj["object"] === "list" && Array.isArray(obj["data"])) return obj["data"].map(unwrap);
  const source = typeof obj["object"] === "string" && obj["attributes"] ? { ...obj["attributes"], ...obj["attributes"].relationships, relationships: undefined } : obj;
  return Object.fromEntries(Object.entries(source).filter(([, v]) => v !== undefined).map(([k, v]) => [k, unwrap(v)]));
}

export class Api {
  constructor(private readonly config: Config) {}

  async request(method: string, path: string, options: { body?: unknown; raw?: string; application?: boolean } = {}): Promise<any> {
    // The bridge credential only ever goes to bridge routes.
    if (this.config.paired && !path.startsWith("/mcp-bridge")) throw new PelicanError(0, "Not available with a bridge pairing.");
    const key = options.application ? this.config.applicationKey : this.config.clientKey;
    const headers: Record<string, string> = { Authorization: `Bearer ${key}`, Accept: "application/json" };
    let body: string | undefined = options.raw;
    if (options.raw !== undefined) headers["Content-Type"] = "text/plain";
    if (options.body !== undefined) {
      body = JSON.stringify(options.body);
      headers["Content-Type"] = "application/json";
    }

    let response: Response;
    try {
      // No redirects: the API key must only ever reach the configured Panel.
      response = await fetch(`${this.config.url}/api${this.config.paired ? "" : options.application ? "/application" : "/client"}${path}`, { method, headers, body, redirect: "error", signal: AbortSignal.timeout(this.config.timeoutMs) });
    } catch (error) {
      throw new PelicanError(0, `Could not reach the Panel (${(error as Error).name}).`);
    }

    const text = await response.text();
    let parsed: any = text;
    if (response.headers.get("content-type")?.includes("json")) {
      try {
        parsed = JSON.parse(text);
      } catch {}
    }
    if (!response.ok) {
      const details = parsed?.errors && Array.isArray(parsed.errors) ? parsed.errors.map((e: any) => e.detail ?? e.code).join("; ") : (parsed?.message ?? response.statusText);
      throw new PelicanError(response.status, `HTTP ${response.status}: ${String(details).slice(0, 500)} ${HINTS[response.status] ?? ""}`.trim());
    }
    return parsed;
  }
}
