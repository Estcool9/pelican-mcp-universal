# Compatibility

Tested end to end (real Panel and plugin code on SQLite, fake Wings/Modrinth/Cloudflare):

| Panel | Modrinth | Subdomains | User Creatable Servers | Register |
|---|---|---|---|---|
| 1.0.0-rc.4 | 1.1.3 | 1.3.0 | 1.1.2 | 1.0.0 |
| 1.0.0-rc.5 | 1.1.3 | 1.4.1 | 1.2.0 | 1.0.0 |

- Egg Selector is proprietary: tested against a stub only, information only.
- Not tested: MySQL/MariaDB/PostgreSQL, real Wings, several real nodes, real Modrinth and Cloudflare, cached routes (`php artisan route:cache` makes the Bridge routes unavailable unless the cache is built with the plugin enabled), PHP 8.5.
- Without third-party plugins the core tools work; the Bridge reports each plugin absent.
- Not supported: Modrinth modpacks, changing a server's egg through Egg Selector, account creation. Modrinth results follow the server's own loader and game version.
- Subdomain actions require the subuser `allocation.*` permissions.
