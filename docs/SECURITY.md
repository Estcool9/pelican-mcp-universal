# Security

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
