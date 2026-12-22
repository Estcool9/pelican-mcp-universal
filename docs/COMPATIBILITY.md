# Compatibility

The end-to-end suite uses a disposable real Pelican Panel checkout and real plugin source, with fake Wings, Modrinth and Cloudflare services. It never uses the production Panel.

## Built-in server: AI clients

Checked on 2026-12-22, Panel 1.0.0 behind nginx with a self-signed certificate on a `.test` host, real Wings:

With 0.4.0: Claude Code sign-in and consent, and MCP Inspector sign-in, tool list and a `diagnose_server` call were repeated; the other details below are from 0.3.0.

| Client | Result |
|---|---|
| Claude Code 2.1.355 | OAuth sign-in and connection verified. No tool call: the test machine had no model account |
| MCP Inspector 2.20.0 | Sign-in, tool list, reads, approval, real backup created by Wings, replay refused |
| Official TypeScript SDKs (2025 and 2026-07-28 protocol) | Automated in CI |
| claude.ai, Claude Desktop, ChatGPT | **Not tested** (they need a publicly reachable Panel) |

## Real Wings

`tests/real-wings/scenario.py` drives the built-in server against a real Panel and Wings with a throwaway egg: creation, installation, diagnosis of a provoked fault, console, file changes and trash, traversal and symlink attempts, limits, backup, failed reinstall, silent Wings, deletion, history and revocation. 52/52 on Panel 1.0.0, 2026-12-22. Not run on rc.4 or rc.5 (those have the fake-Wings suite only).

## Panel and plugin versions

| Panel | Modrinth | Egg Selector | Register | Subdomains | User Creatable Servers | E2E status |
|---|---:|---:|---:|---:|---:|---|
| 1.0.0-rc.4 | 1.1.3 | 1.0.3 | 1.0.0 | 1.3.0 | 1.1.2 | Passed on 2026-12-22 |
| 1.0.0-rc.4 | 1.1.3 | 1.0.3 | 1.0.0 | 1.4.1 | 1.2.0 | Added to CI matrix; pending |
| 1.0.0-rc.5 | 1.1.3 | 1.0.3 | 1.0.0 | 1.4.1 | 1.2.0 | Passed on 2026-12-22 |
| 1.0.0 | 1.1.3 | 1.0.3 | 1.0.0 | 1.4.1 | 1.2.0 | Passed on 2026-12-22, in CI matrix |

Reproduce: `bash tests/e2e/run.sh <panel v1.0.0 checkout with vendor/> <pelican/plugins clone> bfe772fd753759e67635f395564c80a1def32c53` (PHP 8.4, Bun, sqlite3).

The rc.4 + latest-plugin row is the currently reported homelab combination and is tested separately; a successful rc.5 run does not imply rc.4 compatibility.

- Egg Selector is proprietary: tested against a stub only; its integration is information-only.
- Register integration is information-only; it does not create accounts or bypass registration policies.
- Not tested: MySQL/MariaDB/PostgreSQL, real Wings in the automated suite (see below), multiple real nodes, live Modrinth or Cloudflare services, cached routes, PHP 8.5.
- Without third-party plugins, core tools work and the Bridge reports each plugin as absent.
- Not supported: Modrinth modpacks, changing a server's Egg through Egg Selector, or creating accounts.
- Modrinth compatibility follows each server's Egg tags, loader, project type and Minecraft version.
- Subdomain actions require the relevant subuser allocation permissions and administrator policy.
