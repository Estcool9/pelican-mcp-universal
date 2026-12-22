# MCP Bridge (Pelican plugin)

Companion API for [Pelican MCP Universal](https://github.com/Estcool9/pelican-mcp-universal): lets an AI agent use the plugins already installed on your Panel, **read-only by default**, with a human approval in the browser for every change.

It does not run an MCP server and it does not modify the Panel. No database tables.

## Supported plugins

| Plugin | Versions | What an agent can do |
|---|---|---|
| Minecraft Modrinth | 1.1.2 – 1.1.x | search, details, compatible versions, installed, updates, install, update, remove |
| Subdomains | 1.3.0 – 1.4.x | options, list, create, update, delete |
| User Creatable Servers | 1.1.2 – 1.2.x | options, create |
| Egg Selector | 1.0.3 – 1.0.x | information only |
| Register | any | status only |

A plugin that is absent or disabled is reported as such. An untested newer version is read-only; an older one is reported incompatible.

## Install

Admin > Plugins > import the ZIP (or place the `mcp-bridge` folder in `plugins/`), then install it. From a shell: `php artisan p:plugin:install mcp-bridge`.

## Configure

Nothing to do for read-only use. To allow changes, set in the Panel `.env`, then run `php artisan optimize:clear`:

```
MCP_BRIDGE_ACTIONS=modrinth.install,modrinth.update,modrinth.remove,core.power
MCP_BRIDGE_APPROVAL_TTL=10
```

Available: `modrinth.install|update|remove`, `subdomains.create|update|delete`, `user_servers.create`, `core.power`, `core.command`, `core.file_write`, `core.file_delete`, or `*`.

Each change is then approved by the key's owner at `https://<your panel>/mcp-bridge/approvals` (logged-in browser only, API keys cannot reach it). An approval covers one exact operation, once, for a few minutes. Server permissions still apply.

## Update

Import the new ZIP over the old version, or use the Panel's update button when installed from the Hub.

## Uninstall

`php artisan p:plugin:uninstall mcp-bridge`, delete the plugin from Admin > Plugins, and remove the `MCP_BRIDGE_*` lines from `.env`. Pending approvals live in the cache and expire by themselves. Delete the agent's API key in your profile.

## License

GPL-3.0.
