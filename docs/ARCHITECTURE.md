# Architecture

```
AI client --HTTPS, OAuth--> Panel: /mcp-bridge/mcp (MCP Bridge) --> Gateway --> Adapters --> Pelican and installed plugins
                                   /ai-agents : settings, approvals, connected apps

optional: client --> packages/mcp-server --Client API / pairing--> Panel
```

- The plugin answers MCP itself, in PHP, on the Panel's web routes: no daemon. Streamable HTTP without sessions; protocol 2026-07-28 and the 2025 versions.
- OAuth 2.1 for public clients: PKCE S256, dynamic registration, rotating refresh tokens, revocation. Tables `mcp_bridge_clients` and `mcp_bridge_grants` store token hashes only.
- `Gateway` is the single path to adapters for both the built-in server and the standalone one: policy, Panel permissions, approval, activity log.
- The Panel's own features are the `Core` adapter (`Files`, `Diagnosis`, `Provisioning`), which calls Pelican's services and the node's Wings API; its actions become individual tools.
- Pending approvals live in the cache; settings in `storage/app/mcp-bridge-settings.json`.

## Adding a plugin adapter

1. Read the plugin's code at the exact version you support.
2. Add a class in `packages/pelican-bridge/src/Adapters/` extending `Adapter`: id, plugin id, tested version range, scope, actions with validation rules and permissions.
3. Use the plugin's public classes. If it enforces a rule only in its UI, enforce it in the adapter.
4. Register the class in `config/mcp-bridge.php`.
5. Add an end-to-end test (`tests/e2e`), including the disabled case.

No change to either MCP server is needed.

## Tests

`php tests/php/text.php` checks masking, path confinement and the diff. `tests/real-wings` runs against a disposable Panel and Wings.

`bun run typecheck && bun run test && bun run build`, `bash scripts/check-hub.sh`, and end to end:
`PHP=php8.4 bash tests/e2e/run.sh <throwaway panel with composer install> <pelican/plugins clone>` (wipes that Panel's database; Wings, Modrinth and Cloudflare are local fakes).
