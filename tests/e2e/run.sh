#!/usr/bin/env bash
# Full end-to-end run: MCP client -> MCP server -> real Panel + real plugins -> fake Wings/Modrinth/Cloudflare.
# Usage: run.sh <throwaway panel checkout> <pelican/plugins clone> [plugins ref]
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
export PHP=${PHP:-php}
PANEL=$(realpath "$1")
PLUGINS=$(realpath "$2")
bun "$HERE/fakes.ts" >/tmp/e2e-fakes.log 2>&1 & FAKES=$!
trap 'kill $FAKES 2>/dev/null || true' EXIT
sleep 1
bash "$HERE/setup-panel.sh" "$PANEL" "$PLUGINS" /tmp/e2e-keys.json "${3:-HEAD}" >/tmp/e2e-setup.log 2>&1 || { tail -30 /tmp/e2e-setup.log; exit 1; }
# Needs the fake node: creating a server talks to it.
(cd "$PANEL" && $PHP artisan tinker --execute "require '$HERE/overlimit.php';") | tee /tmp/e2e-overlimit.log
grep -q "overlimit ok" /tmp/e2e-overlimit.log
(cd "$PANEL" && $PHP artisan tinker --execute "require '$HERE/automatic.php';") | tee /tmp/e2e-automatic.log
grep -q "automatic ok" /tmp/e2e-automatic.log
(cd "$PANEL" && $PHP artisan tinker --execute "require '$HERE/eula.php';") | tee /tmp/e2e-eula.log
grep -q "eula ok" /tmp/e2e-eula.log
kill $FAKES; wait $FAKES 2>/dev/null || true
cd "$HERE/../../packages/mcp-server"
E2E_PANEL="$PANEL" E2E_KEYS=/tmp/e2e-keys.json bun run test:e2e
