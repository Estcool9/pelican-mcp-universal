#!/usr/bin/env bash
# Installable plugin ZIP from the committed files: one top folder named like the plugin id.
set -euo pipefail
cd "$(dirname "$0")/.."
V=$(node -p 'require("./packages/pelican-bridge/plugin.json").version')
git archive --format=zip --prefix=mcp-bridge/ -o "mcp-bridge-$V.zip" HEAD:packages/pelican-bridge
echo "mcp-bridge-$V.zip"
