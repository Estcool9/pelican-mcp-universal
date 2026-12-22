# Architecture

```
MCP client --stdio / HTTP+bearer--> mcp-server --Client API (+ optional Application API)--> Pelican Panel
                                                \--/api/client/mcp-bridge--> MCP Bridge --> installed plugins
```

- The MCP server holds no Panel logic and needs only HTTPS access to the Panel. Wings is never contacted directly.
- The Bridge reuses the Panel's client API middleware (key authentication, server access, rate limit), permissions and activity log. It calls plugin classes; it stores pending approvals in the cache and has no migrations.
- The MCP server builds `<adapter>_read` / `<adapter>_change` tools from the Bridge's manifest.

## Adding a plugin adapter

1. Read the plugin's code at the exact version you support.
2. Add a class in `packages/pelican-bridge/src/Adapters/` extending `Adapter`: id, plugin id, tested version range, scope, actions with validation rules and permissions.
3. Use the plugin's public classes. If it enforces a rule only in its UI, enforce it in the adapter.
4. Register the class in `config/mcp-bridge.php`.
5. Add an end-to-end test (`tests/e2e`), including the disabled case.

No change to the MCP server is needed.

## Tests

`bun run typecheck && bun run test && bun run build`, `bash scripts/check-hub.sh`, and end to end:
`PHP=php8.4 bash tests/e2e/run.sh <throwaway panel with composer install> <pelican/plugins clone>` (wipes that Panel's database; Wings, Modrinth and Cloudflare are local fakes).
