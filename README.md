# Pelican MCP Universal

An agent-first Model Context Protocol (MCP) server for Pelican Panel.

**Goal:** give AI agents a compact, predictable interface for managing Pelican and game servers without exposing a confusing catalogue of low-level API calls.

## Design principles

- **Agent-first:** small, task-oriented tools with clear names, strict input schemas, and concise outputs.
- **Complete administration:** servers, users, nodes, allocations, eggs, databases, backups, schedules, files, startup, power, and console.
- **Minecraft-aware:** mods, plugins, modpacks, loaders, versions, compatibility checks, and diagnostics.
- **Reuse before reimplementing:** integrate with the installed Pelican Minecraft Modrinth plugin through a supported companion-plugin bridge where possible. Do not duplicate its installer logic.
- **Least privilege:** separate read-only, server-scoped, and application-admin credentials; destructive actions require explicit confirmation.
- **Portable:** local STDIO and remote Streamable HTTP transports; Docker-first deployment; no dependency on MCPHub.
- **Token-efficient:** discover capabilities once, expose focused tool groups, bound logs and result sizes, and return summaries rather than raw payloads.

## Project status

This repository is the independent project home. The upstream project used as the initial implementation reference is [NYSebizo/pelican-mcp](https://github.com/NYSebizo/pelican-mcp), licensed MIT. The separate fork at [Estcool9/pelican-mcp](https://github.com/Estcool9/pelican-mcp) is retained only as an upstream snapshot/reference; this repository is intended to evolve independently.

The implementation has not yet been imported or validated against a live Panel. Do not use this repository in production until the security review, tests, and compatibility checks are complete.

## Planned transports

- **STDIO** for local MCP clients.
- **Streamable HTTP** for remote agents and MCP gateways such as MCPHub.

## Planned tool groups

| Group | Examples |
|---|---|
| Core | `pelican_status`, `discover_capabilities` |
| Servers | `server_list`, `server_inspect`, `server_create`, `server_update`, `server_delete` |
| Runtime | `server_start`, `server_stop`, `server_restart`, `server_console`, `server_logs` |
| Files | `server_file_list`, `server_file_read`, `server_file_write`, `server_file_delete` |
| Eggs | `egg_list`, `egg_inspect`, `egg_import`, `egg_export` |
| Minecraft | `minecraft_search`, `minecraft_install_project`, `minecraft_update_projects`, `minecraft_remove_project`, `minecraft_modpack_install` |
| Operations | `backup_create`, `backup_restore`, `schedule_manage`, `allocation_manage` |
| Administration | `user_manage`, `node_manage`, `database_manage`, `plugin_discover` |

Exact tool names and schemas may change during implementation. Prefer a small number of high-value workflows over mirroring every low-level endpoint.

## Configuration

Configuration will use environment variables and a validated config file. Secrets must never be logged or returned by tools. See [docs/SECURITY.md](docs/SECURITY.md).

## Development

The initial implementation is being evaluated against the upstream MIT project. Before adopting code, preserve its license and notices, audit dependencies and API permissions, and add tests for Pelican compatibility.

See:
- [Architecture](docs/ARCHITECTURE.md)
- [Tool design](docs/TOOL-DESIGN.md)
- [Security](docs/SECURITY.md)
- [Roadmap](docs/ROADMAP.md)
- [Contributing](CONTRIBUTING.md)

## License

MIT. This project must retain applicable upstream copyright and license notices for any reused source files.
