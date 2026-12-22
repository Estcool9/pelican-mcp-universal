import { describe, expect, test } from "bun:test";
import { McpServer } from "@modelcontextprotocol/sdk/server/mcp.js";
import { loadConfig } from "../src/config.ts";
import { startHttp } from "../src/http.ts";
import { MAX_OUTPUT, redact, render } from "../src/redact.ts";
import { unwrap } from "../src/api.ts";

const base = { PELICAN_URL: "https://panel.example.test/", PELICAN_CLIENT_API_KEY: "k" };

describe("config", () => {
  test("defaults to read-only stdio", () => {
    expect(loadConfig(base)).toMatchObject({ url: "https://panel.example.test", write: false, transport: "stdio", host: "127.0.0.1" });
  });
  test("rejects unsafe or missing values", () => {
    expect(() => loadConfig({})).toThrow("PELICAN_URL");
    expect(() => loadConfig({ PELICAN_URL: base.PELICAN_URL })).toThrow("PELICAN_CLIENT_API_KEY");
    expect(() => loadConfig({ ...base, PELICAN_MODE: "admin" })).toThrow("PELICAN_MODE");
    expect(() => loadConfig({ ...base, MCP_TRANSPORT: "http", MCP_AUTH_TOKEN: "short" })).toThrow("32");
    expect(() => loadConfig({ ...base, MCP_PORT: "-1" })).toThrow("MCP_PORT");
  });
});

describe("output", () => {
  test("masks secrets in objects, variables, text and known values", () => {
    const clean = JSON.stringify(redact({ password: "hunter2", env_variable: "RCON_PASSWORD", server_value: "abc", text: "rcon.password=abc\nmotd=hi", other: "known-value" }, ["known-value"]));
    for (const secret of ["hunter2", "abc", "known-value"]) expect(clean).not.toContain(secret);
    expect(clean).toContain("motd=hi");
  });
  test("is bounded", () => {
    expect(render("x".repeat(MAX_OUTPUT * 2)).length).toBeLessThan(MAX_OUTPUT + 100);
  });
  test("unwraps Panel envelopes", () => {
    expect(unwrap({ object: "list", data: [{ object: "server", attributes: { name: "a" } }] })).toEqual([{ name: "a" }]);
  });
});

test("HTTP transport enforces token, origin, method and size", async () => {
  const token = "t".repeat(32);
  const server = startHttp(loadConfig({ ...base, MCP_TRANSPORT: "http", MCP_AUTH_TOKEN: token, MCP_PORT: "38475" }), async () => new McpServer({ name: "t", version: "1" }));
  await new Promise((resolve) => server.once("listening", resolve));
  const call = (path: string, init: RequestInit = {}) => fetch(`http://127.0.0.1:38475${path}`, init).then((r) => r.status);
  const auth = { authorization: `Bearer ${token}` };
  try {
    expect(await call("/healthz")).toBe(200);
    expect(await call("/mcp", { method: "POST" })).toBe(401);
    expect(await call("/mcp", { method: "POST", headers: { ...auth, origin: "https://evil.example" } })).toBe(403);
    expect(await call("/mcp", { headers: auth })).toBe(405);
    expect(await call("/mcp", { method: "POST", headers: auth, body: "x".repeat(300_000) })).toBe(413);
    expect(await call("/mcp", { method: "POST", headers: auth, body: "nope" })).toBe(400);
  } finally {
    server.close();
  }
});
