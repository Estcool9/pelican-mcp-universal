# Compatibility

The end-to-end suite uses a disposable real Pelican Panel checkout and real plugin source, with fake Wings, Modrinth and Cloudflare services. It never uses the production Panel.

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
- Not tested: MySQL/MariaDB/PostgreSQL, real Wings, multiple real nodes, live Modrinth or Cloudflare services, cached routes, PHP 8.5.
- Without third-party plugins, core tools work and the Bridge reports each plugin as absent.
- Not supported: Modrinth modpacks, changing a server's Egg through Egg Selector, or creating accounts.
- Modrinth compatibility follows each server's Egg tags, loader, project type and Minecraft version.
- Subdomain actions require the relevant subuser allocation permissions and administrator policy.
