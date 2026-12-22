# MCP Bridge (Pelican plugin)

An MCP server built into your Pelican Panel. Connect Claude, ChatGPT or another AI agent with OAuth: **read-only by default**, and every change waits for your approval in the Panel. Nothing else to run, no API key, no terminal.

## Get started

1. Admin > Plugins: import the ZIP (or install from the Pelican Hub once listed), then install it. Imported over 0.2.x, it updates in place.
2. Open **AI agents (MCP)** (admin sidebar, or your user menu). Tick **Enable MCP for this Panel**, tick the changes agents may ask for, save.
3. Copy the address shown there, `https://<your panel>/mcp`, and add it to your AI client:
   - Claude: Customize > Connectors > add a custom connector.
   - ChatGPT (web): chatgpt.com/plugins > add a custom MCP server.
   - Claude Code: `claude mcp add --transport http pelican https://<your panel>/mcp`
4. Your browser opens: sign in to Pelican, choose the servers and permissions, authorize.
5. When the agent asks for a change, approve or deny it on the same **AI agents (MCP)** page.

The page warns you if something is wrong (HTTP instead of HTTPS, reverse proxy not trusted, plugin tables missing). Behind a reverse proxy, add it under Admin > Settings > Trusted proxies.

Claude and ChatGPT connect from their own cloud, so the Panel must be reachable from the Internet over HTTPS with a valid certificate.

## What an agent can do

| Source | Versions | Actions |
|---|---|---|
| Pelican (built in) | | status and usage, backups list; start, stop, restart, force stop, create backup |
| Minecraft Modrinth | 1.1.2 – 1.1.x | search, details, compatible versions, installed, updates; install, update, remove |
| Subdomains | 1.3.0 – 1.4.x | options, list; create, update, delete |
| User Creatable Servers | 1.1.2 – 1.2.x | options; create |
| Egg Selector | 1.0.3 – 1.0.x | information only |
| Register | any | status only |

A plugin that is absent or disabled is not offered. An untested newer version is read-only; an older one is reported incompatible. No console and no file access through this connection.

## Safety

- A change needs all of: allowed by the administrator, granted by you to that application, your Panel permission on that server, and your approval of that exact operation (once, 10 minutes).
- Permissions are checked on every call. **Revoke** cuts an application off immediately; changing your password disconnects them all.
- Your Panel's two-factor requirement also applies to the consent page.

## Limits

- The Panel URL must be the root of a host, not a sub-folder.
- OAuth clients register dynamically (DCR). Client ID Metadata Documents are not supported.
- Clients running inside a web page are not supported (no CORS).

## Advanced: external MCP server

The standalone server in this repository (stdio or HTTP) still works, including its pairing with this plugin (`php artisan mcp-bridge:pair`, approvals at `/mcp-bridge/approvals`, `MCP_BRIDGE_ACTIONS` as a fallback while no settings have been saved). See the [main README](https://github.com/Estcool9/pelican-mcp-universal#readme).

## Uninstall

Admin > Plugins > uninstall: this removes its tables, so connected applications stop working. `storage/app/mcp-bridge-*.json` may be deleted by hand.

## License

GPL-3.0.
