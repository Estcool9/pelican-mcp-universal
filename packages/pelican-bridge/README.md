# MCP Bridge (Pelican plugin)

An MCP server built into your Pelican Panel. Connect Claude, ChatGPT or another AI agent with OAuth: **read-only by default**, and changes wait for your approval in the Panel unless you turn on automatic approval. Nothing else to run, no API key, no terminal.

## Get started

1. Admin > Plugins: import the ZIP (or install from the Pelican Hub once listed), then install it. Imported over 0.2.x or 0.3.0, it updates in place; already connected applications keep their old permissions, so revoke and reconnect them to grant the new tools.
   Upgrading from 0.6 or older: the address changed from `/mcp` to `/mcp-bridge/mcp`. Remove the connector in your AI client, add it again with the new address, and revoke the old application.
2. Open **AI agents (MCP)** (admin sidebar, or your user menu). Tick **Enable MCP for this Panel**, tick the changes agents may ask for, save. Reading categories are on until you untick them.
3. Copy the address shown there, `https://<your panel>/mcp-bridge/mcp`, and add it to your AI client:
   - Claude: Customize > Connectors > add a custom connector.
   - ChatGPT (web): chatgpt.com/plugins > add a custom MCP server.
   - Claude Code: `claude mcp add --transport http pelican https://<your panel>/mcp-bridge/mcp`
4. Your browser opens: sign in to Pelican, choose the servers (or all of them, including future ones) and permissions, authorize. An administrator can also allow agents to create servers past a node's declared limits (off by default).
5. When the agent asks for a change, approve or deny it on the same **AI agents (MCP)** page.

Under **AI agents**, you can turn on automatic approval for one application (off by default). It covers creating, configuring, starting and stopping servers, changing and renaming files, creating databases and backups, and installing or updating plugins. Everything else, including deleting, reinstalling, killing and console commands still ask. The history offers **Undo** for file changes.

**Accept Minecraft EULA**, next to it, records your own acceptance of the [Minecraft EULA](https://aka.ms/MinecraftEULA) for that application: it then sets `eula=true` on the Minecraft servers it creates for you.

Secrets stay in the Panel: in a file, an agent writes `{{shared_secret}}` (Velocity forwarding) or `{{db_password:<database>}}` and the value is filled in when the file is written. It is masked when read back.

The page warns you if something is wrong (HTTP instead of HTTPS, reverse proxy not trusted, plugin tables missing). Behind a reverse proxy, add it under Admin > Settings > Trusted proxies.

Claude and ChatGPT connect from their own cloud, so the Panel must be reachable from the Internet over HTTPS with a valid certificate.

## What an agent can do

| Category | Tools | Needs approval |
|---|---|---|
| Find servers and plugins | `discover_capabilities` | no |
| Server information | `get_server` | no |
| Diagnosis and console | `diagnose_server`, `get_console` (console or install log) | no |
| Console commands (game server only) | `send_console_command` | yes |
| Start and stop | `power_server` (start, stop, restart, kill) | yes |
| Files | `list_files`, `read_file` | no |
| File changes | `edit_file` (diff shown first, old version copied to `.mcp-backups`), `rename_file` | yes |
| File deletion | `delete_file` (to `.mcp-trash`; permanent only from there) | yes |
| Configuration | `update_server` (name, description, startup variables), `set_server_limits` (administrators) | yes |
| Creation and installation | `list_deploy_options`, `create_server`, `reinstall_server`, `delete_server` | changes yes |
| Backups | `list_backups`, `create_backup` | creation yes |
| Databases | `list_databases`, `create_database` (the password is never shown to the agent) | creation yes |

An application only sees the tools you granted and your Panel account allows. A server it creates is added to its server list; you are told so before approving.

Ask it things like "why does my server not start?", "set view-distance to 10" or "create a Paper server with 6 GB and 4 CPU".

### Installed plugins

Each usable plugin adds `<name>_read` and `<name>_change`.

| Plugin | Versions | Actions |
|---|---|---|
| Minecraft Modrinth | 1.1.2 – 1.1.x | search, details, compatible versions, installed, updates; install, update, remove |
| Subdomains | 1.3.0 – 1.4.x | options, list; create, update, delete |
| User Creatable Servers | 1.1.2 – 1.2.x | options; create |
| Egg Selector | 1.0.3 – 1.0.x | information only |
| Register | any | status only |

A plugin that is absent or disabled is not offered. An untested newer version is read-only; an older one is reported incompatible.

## Safety

- A change needs all of: allowed by the administrator, granted by you to that application, your Panel permission on that server, and your approval of that exact operation (once, 10 minutes) unless you turned on automatic approval for that application.
- The game console is the only console: there is no shell, SSH or host file access. Paths stay inside the server folder, symbolic links are not followed, key files stay closed and values that look like passwords or tokens are masked (pattern based, not a guarantee).
- Permissions are checked on every call. **Revoke** cuts an application off immediately; changing your password disconnects them all.
- Your Panel's two-factor requirement also applies to the consent page.

## Limits

- Text files up to 256 KB; binary files cannot be read or written. Masked secrets cannot be copied into a new content: edit the other lines.
- No nodes, allocations, firewall or host configuration: an administrator adds them.
- Schedules, restoring backups, deleting databases and installing Panel plugins are not covered.
- A server still installing, or whose install failed, keeps its files closed (as in the Panel); its status and install log stay readable.
- The Panel URL must be the root of a host, not a sub-folder.
- OAuth clients register dynamically (DCR). Client ID Metadata Documents are not supported.
- Clients running inside a web page are not supported (no CORS).

## Advanced: external MCP server

The standalone server in this repository (stdio or HTTP) still works, including its pairing with this plugin (`php artisan mcp-bridge:pair`, approvals at `/mcp-bridge/approvals`, `MCP_BRIDGE_ACTIONS` as a fallback while no settings have been saved). See the [main README](https://github.com/Estcool9/pelican-mcp-universal#readme).

## Uninstall

Admin > Plugins > uninstall: this removes its tables, so connected applications stop working. `storage/app/mcp-bridge-*.json` may be deleted by hand.

## License

GPL-3.0.
