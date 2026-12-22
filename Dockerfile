FROM oven/bun:1-alpine AS build
WORKDIR /app
COPY package.json bun.lock ./
COPY packages/mcp-server/package.json packages/mcp-server/
RUN bun install --frozen-lockfile --ignore-scripts
COPY packages/mcp-server packages/mcp-server
RUN bun run build

FROM node:22-alpine
WORKDIR /app
COPY --from=build /app/packages/mcp-server/dist/index.js ./index.js
COPY LICENSE NOTICE ./
ENV NODE_ENV=production MCP_TRANSPORT=http MCP_HOST=0.0.0.0 MCP_PORT=3000
USER node
EXPOSE 3000
HEALTHCHECK --interval=30s --timeout=5s CMD wget -qO- http://127.0.0.1:3000/healthz || exit 1
ENTRYPOINT ["node", "/app/index.js"]
