import { createHash, timingSafeEqual } from "node:crypto";
import { createServer as createHttpServer, type Server } from "node:http";
import type { McpServer } from "@modelcontextprotocol/sdk/server/mcp.js";
import { StreamableHTTPServerTransport } from "@modelcontextprotocol/sdk/server/streamableHttp.js";
import type { Config } from "./config.ts";

const MAX_BODY = 256 * 1024;
const digest = (s: string) => createHash("sha256").update(s).digest();

/** Stateless Streamable HTTP with a bearer token. TLS belongs to your reverse proxy. */
export function startHttp(config: Config, build: () => Promise<McpServer>): Server {
  const expected = digest(`Bearer ${config.authToken}`);
  const server = createHttpServer(async (req, res) => {
    const end = (status: number, body = "") => res.writeHead(status, { "content-type": "text/plain" }).end(body);
    try {
      if (req.url === "/healthz") return end(200, "ok");
      if (req.url !== "/mcp") return end(404);
      const origin = req.headers.origin;
      if (origin && !config.allowedOrigins.includes(origin)) return end(403, "origin not allowed");
      if (!timingSafeEqual(digest(req.headers.authorization ?? ""), expected)) return end(401, "unauthorized");
      if (req.method !== "POST") return end(405);

      const chunks: Buffer[] = [];
      let size = 0;
      for await (const chunk of req) {
        size += chunk.length;
        if (size > MAX_BODY) return end(413, "too large");
        chunks.push(chunk);
      }
      let body: unknown;
      try {
        body = JSON.parse(Buffer.concat(chunks).toString());
      } catch {
        return end(400, "invalid JSON");
      }

      const mcp = await build();
      const transport = new StreamableHTTPServerTransport({ sessionIdGenerator: undefined });
      res.on("close", () => void mcp.close());
      await mcp.connect(transport);
      await transport.handleRequest(req, res, body);
    } catch (error) {
      console.error("request failed:", (error as Error).message);
      if (!res.headersSent) end(500);
    }
  });
  server.requestTimeout = 200_000;
  server.headersTimeout = 15_000;
  return server.listen(config.port, config.host);
}
