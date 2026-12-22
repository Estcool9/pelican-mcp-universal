#!/usr/bin/env bash
# Pre-submission checks for the Pelican Hub package.
set -euo pipefail
cd "$(dirname "$0")/.."
B=packages/pelican-bridge
node -e '
const p = require("./packages/pelican-bridge/plugin.json"), s = require("./packages/mcp-server/package.json");
const fail = (m) => { console.error(m); process.exit(1); };
if (p.id !== "mcp-bridge") fail("plugin id must match the ZIP folder name");
if (p.meta) fail("remove meta from plugin.json");
if (p.version !== s.version) fail("plugin and server versions differ");
'
# Function names the Hub scanner rejects (list: jerajerajerajera/PelicanSimplify, unofficial).
if grep -rnE '(^|[^A-Za-z0-9_$])(file_put_contents|exec|unlink|fwrite|copy|rename|mkdir|rmdir|link|symlink|chmod|chown|chgrp|lchown|lchgrp|touch|fputs|ftruncate|move_uploaded_file|shell_exec|system|passthru|proc_open|popen|pcntl_exec|eval)[[:space:]]*\(' --include='*.php' "$B"; then
  echo "banned function name found" >&2; exit 1
fi
find "$B" -name '*.php' -print0 | xargs -0 -n1 ${PHP:-php} -l >/dev/null
echo "hub checks OK"
