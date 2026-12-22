# Architecture

## Components

1. **MCP core** — transport, authentication, validation, structured errors, tool registration.
2. **Pelican API adapter** — API Client and API Application adapters with explicit capability/permission boundaries.
3. **Wings adapter** — console WebSocket and supported runtime operations. Never expose a raw unrestricted shell.
4. **Workflow layer** — compact task-level tools that orchestrate multiple API calls and return concise summaries.
5. **Minecraft integration** — a provider interface with a preferred Pelican Modrinth companion-plugin provider and a fallback direct Modrinth provider.
6. **Capability discovery** — detects Panel version, API support, installed companion-plugin version/features, and enabled tool groups.

## Minecraft plugin reuse

The target Panel already has the Pelican Minecraft Modrinth plugin installed. The MCP must reuse its behavior rather than implement a second installer.

A separate MCP process cannot safely invoke an in-process PHP service class directly. Preferred integration:
- Build a small companion Pelican plugin/bridge that exposes narrowly scoped, authenticated operations backed by the installed Minecraft Modrinth service.
- Confirm the actual Pelican plugin routing/extension API before implementation.
- Bridge operations should cover project search/details, compatible version resolution, install, update, and removal, subject to what the installed plugin truly supports.
- Do not expose arbitrary PHP execution, unrestricted file access, or secrets.
- If a supported bridge cannot be implemented, use a clearly documented provider fallback via Modrinth API plus Pelican/Wings file operations. Never claim that this fallback is using the installed plugin.

The MCP should degrade gracefully when the companion plugin is absent: report capability unavailable and keep general Pelican administration functional.

## Deployment

- STDIO: run locally with a dedicated environment configuration.
- HTTP: run as a separate unprivileged container and connect to Pelican over HTTPS.
- MCPHub is an optional gateway, not a required dependency.
- No direct database access.
- No host root, Docker socket, Proxmox API, or unrestricted shell access.

## Token efficiency

- Default to a compact toolset; group tools by domain.
- Use `discover_capabilities` to avoid asking the model to guess available operations.
- Keep descriptions short and schemas strict.
- Bound log output (default 100 lines; hard cap configurable).
- Return IDs, statuses, short summaries, and explicit next steps; omit full API payloads by default.
- Support optional detail levels: `summary` and `full`.
- Never expose all tools from all domains if the client supports toolset filtering.
