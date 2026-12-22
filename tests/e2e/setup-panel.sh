#!/usr/bin/env bash
# Builds a throwaway Panel with the real plugins. NEVER point it at a Panel you care about: it wipes the database.
# Usage: setup-panel.sh <panel checkout with vendor/> <pelican/plugins clone> <keys.json> [plugins git ref]
# The fakes (fakes.ts) must already be listening: seeding calls them.
set -euo pipefail
PANEL=$(realpath "$1"); PLUGINS=$(realpath "$2"); OUT=$(realpath -m "$3"); REF=${4:-HEAD}
HERE=$(cd "$(dirname "$0")" && pwd); ROOT=$(cd "$HERE/../.." && pwd)
PHP=${PHP:-php}
cd "$PANEL"
rm -rf plugins/* storage/logs/*.log database/e2e.sqlite storage/framework/cache/data/* bootstrap/cache/*.php
touch database/e2e.sqlite
cat > .env <<ENV
APP_ENV=production
APP_DEBUG=false
APP_KEY=base64:$(head -c 32 /dev/urandom | base64)
APP_URL=http://127.0.0.1:${PANEL_PORT:-8391}
APP_INSTALLED=true
DB_CONNECTION=sqlite
DB_DATABASE=$PANEL/database/e2e.sqlite
CACHE_STORE=${CACHE_STORE:-file}
REDIS_CLIENT=${REDIS_CLIENT:-predis}
REDIS_HOST=127.0.0.1
SESSION_DRIVER=file
QUEUE_CONNECTION=sync
SESSION_SECURE_COOKIE=false
FAKE_PORT=8390
CLOUDFLARE_TOKEN=cf-test-token-do-not-leak
MCP_BRIDGE_ACTIONS=modrinth.install,modrinth.update,modrinth.remove,subdomains.create,subdomains.delete,user_servers.create,core.power,core.command,core.file_write,core.file_delete
ENV
cp "$HERE/fixtures/FakeUpstreamsProvider.php" app/Providers/
grep -q FakeUpstreamsProvider bootstrap/providers.php || sed -i 's/^return \[/return [\n    App\\Providers\\FakeUpstreamsProvider::class,/' bootstrap/providers.php
$PHP artisan package:discover -q
$PHP artisan migrate --seed --force -q
for p in minecraft-modrinth register subdomains user-creatable-servers; do
  mkdir -p "plugins/$p"; git -C "$PLUGINS" archive "$REF" "$p" | tar -x -C plugins
done
cp -r "$HERE/fixtures/egg-selector" plugins/
cp -r "$ROOT/packages/pelican-bridge" plugins/mcp-bridge
for p in minecraft-modrinth register subdomains user-creatable-servers egg-selector mcp-bridge; do $PHP artisan p:plugin:install "$p" --no-interaction; done
$PHP artisan optimize:clear -q
$PHP "$HERE/fixtures/seed.php" "$PANEL" "$OUT"
echo "UCS_ALLOWED_EGGS=$(node -e 'console.log(require(process.argv[1]).paperEgg)' "$OUT")" >> .env
