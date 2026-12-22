#!/usr/bin/env node
import { StdioServerTransport } from "@modelcontextprotocol/sdk/server/stdio.js";
import { Api } from "./api.ts";
import { loadConfig } from "./config.ts";
import { startHttp } from "./http.ts";
import { createServer, detectBridge, VERSION } from "./server.ts";

try {
  const config = loadConfig();
  if (config.url.startsWith("http://") && !/^http:\/\/(localhost|127\.|\[::1\])/.test(config.url)) console.error("Warning: PELICAN_URL is not HTTPS, the API key travels in clear text.");
  const build = async () => createServer(config, await detectBridge(new Api(config)));

  if (config.transport === "http") {
    startHttp(config, build);
    console.error(`pelican-mcp-universal ${VERSION} listening on ${config.host}:${config.port}/mcp (${config.write ? "write" : "read-only"})`);
  } else {
    await (await build()).connect(new StdioServerTransport());
    console.error(`pelican-mcp-universal ${VERSION} ready on stdio (${config.write ? "write" : "read-only"})`);
  }
} catch (error) {
  console.error(`pelican-mcp-universal: ${(error as Error).message}`);
  process.exit(1);
}
