# Roadmap

## Phase 0 — Baseline and source audit
- [ ] Audit upstream NYSebizo/pelican-mcp source, tests, releases, and dependencies.
- [ ] Import the MIT-licensed implementation into this independent repository while preserving notices.
- [ ] Rename package, binary, documentation, and environment variables.
- [ ] Add independent project metadata and CI.

## Phase 1 — Compact MCP core
- [ ] STDIO transport.
- [ ] Streamable HTTP transport with authentication.
- [ ] Strict schemas, structured errors, bounded outputs.
- [ ] Toolset filtering and capability discovery.
- [ ] Read-only integration tests.

## Phase 2 — Full Pelican administration
- [ ] Servers, users, nodes, allocations, eggs.
- [ ] Console, files, backups, databases, schedules.
- [ ] Safe confirmation and audit policy.
- [ ] Panel compatibility matrix.

## Phase 3 — Minecraft plugin bridge
- [ ] Inspect installed Minecraft Modrinth plugin source and supported extension hooks.
- [ ] Design a minimal companion Pelican plugin API bridge backed by the existing plugin service.
- [ ] Search, resolve compatible versions, install, update, remove.
- [ ] Modpack workflow only after validating the existing plugin's actual capabilities.
- [ ] Fallback provider clearly separated from plugin-backed provider.

## Phase 4 — Live validation
- [ ] Unit and integration tests.
- [ ] Docker build and local STDIO/HTTP smoke tests.
- [ ] Read-only test against the user's Panel.
- [ ] Write test on a disposable test server only.
- [ ] Install the companion plugin only after explicit approval and backup.
- [ ] Validate Minecraft operations on a disposable server.
- [ ] Document rollback and remove test artifacts.

## Phase 5 — Release
- [ ] Docker image and compose example.
- [ ] npm package.
- [ ] English documentation and quick start.
- [ ] CI, versioning, changelog, security policy.
- [ ] Independent public release.
