# Security

## Built-in server (MCP Bridge, `/mcp-bridge/mcp`)

- Disabled until the administrator enables it; no write action allowed until ticked.
- OAuth sign-in in the Panel's own session, with its two-factor requirement. The user picks servers and actions per application.
- Access tokens last 1 hour, refresh tokens rotate (30 days); only SHA-256 hashes are stored. Revoke is immediate.
- Server, action and Panel permission are checked on every call. Approvals are bound to the application, account, server, operation and parameters; single use; 10 minutes.
- Files go through Wings, which confines paths to the server folder. The plugin also refuses `..`, never reads or writes a symbolic link, keeps key files closed, caps sizes and masks values that look like secrets. Editing shows a diff, refuses if the file changed since, and keeps the previous version in `.mcp-backups`. Those copies count against the server's disk and are not cleaned automatically.
- The only console is the game server's. Its commands can be powerful inside the game: each one is approved by a human.
- Reading categories can be turned off by the administrator. Reads need no approval: whatever an application may read is sent to its AI provider.
- Redirect URIs: HTTPS, loopback HTTP, or an app's own scheme. Registration and token endpoints are rate limited.
- Client names are self-declared: the consent page shows where you will be sent back. Authorize only a sign-in you started.
- An agent that can drive your logged-in browser could click "Approve once". Do not give it that.

The rest of this file also covers the standalone server.

## What protects you

- Read-only by default, on both sides.
- Changes need a human approval bound to account, server, operation and parameters; single use; expires (10 min).
- The Panel's own authentication, server ownership, subuser permissions and rate limit apply.
- Strict input validation, size limits and timeouts; secrets masked in outputs; API redirects refused.
- HTTP transport: bearer token of at least 32 characters, Origin check, bound to 127.0.0.1 unless configured.
- No database access, Docker socket, shell, PHP execution or Wings configuration.
- Plugin changes are written to the Panel activity log (core actions are logged by the Panel itself).

## Limits you should know

- A Panel Client API key has all the rights of its account. Someone who steals it does not need the MCP server or its locks. Use a dedicated, restricted account.
- Approvals assume the agent cannot drive your logged-in browser. An agent with browser control could click "approve".
- Without the Bridge, confirmation relies on the MCP client's prompt.
- File contents, logs and plugin descriptions are untrusted text and may try to instruct the agent.
- Secret masking is pattern based; do not treat it as a guarantee.
- The HTTP transport has no per-user accounts: one token, one Panel account.

## Reporting a vulnerability

Use GitHub's private vulnerability reporting on this repository. Do not open a public issue.

## Bridge pairing (recommended)

The MCP server can run without any Pelican API key:

1. `PELICAN_BRIDGE_CREDENTIAL=/path/credential pelican-mcp-universal pair` creates a random credential (mode 0600) and prints only its SHA-256 fingerprint.
2. On the Panel: `php artisan mcp-bridge:pair <fingerprint> --user=<user>` (run as the web server user).
3. Start the server with `PELICAN_URL`, `PELICAN_BRIDGE_CREDENTIAL` and, for changes, `PELICAN_MODE=write`.

The credential works on `/api/mcp-bridge/*` only. The Panel Client and Application APIs reject it, so it cannot go around approvals. Paired mode offers discovery, the server list and plugin actions: no console, power, files or backups. Changes need `MCP_BRIDGE_ACTIONS` and an approval by the paired user in a browser session.

Revoke: `php artisan mcp-bridge:unpair`. Rotate: delete the credential file and pair again. The Panel stores only the fingerprint, in `storage/app/mcp-bridge-agents.json`.

With a Pelican Client API key instead, remember that the key has every right of its account and can call the Panel API directly, without approvals.
