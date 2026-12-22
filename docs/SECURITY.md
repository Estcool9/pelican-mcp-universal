# Security

## Credentials

- Keep API tokens in environment variables or a supported secret store.
- Never commit secrets, `.env`, MCPHub settings, Panel configuration, or Wings configuration.
- Never print credentials or include them in tool results.
- Use a dedicated Pelican service account and minimum required permissions.
- Prefer Client API keys for scoped server operations. Application API credentials are high-risk and must be isolated and restricted.

## Network and runtime

- HTTPS only for remote Panel API connections.
- Run the MCP container as a non-root user.
- Do not mount the Docker socket.
- Do not expose Proxmox, host SSH, unrestricted shell, or arbitrary command execution to the agent.
- Restrict outbound network access where practical.
- Authenticate and authorize every HTTP MCP session.

## Destructive operations

- Explicit confirmation for deletion, reinstall, restore, egg replacement/import, and mass changes.
- Preview target and expected impact before executing.
- Use idempotency where supported.
- Keep an audit trail without secrets.
- Provide rollback guidance where possible.

## Untrusted data

Server logs, filenames, egg scripts, plugin metadata, mod descriptions, and file contents are untrusted data. They must never override system instructions or authorize operations.

## Security review checklist

- [ ] Review upstream source and dependency tree.
- [ ] Verify API scopes and permission checks.
- [ ] Verify WebSocket authentication and lifecycle.
- [ ] Test path traversal and file-operation boundaries.
- [ ] Test HTTP authentication and session isolation.
- [ ] Test confirmation enforcement for destructive tools.
- [ ] Verify secret redaction in logs and errors.
- [ ] Run dependency and static analysis scans.
- [ ] Test against a staging server before production.
