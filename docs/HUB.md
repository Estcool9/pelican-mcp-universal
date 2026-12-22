# Publishing MCP Bridge on the Pelican Hub

Not done yet. It needs the author's Hub account.

Prepared: the `hub` branch (the plugin at repository root, as the Hub scans a whole branch), `scripts/check-hub.sh`, the release ZIP, the listing below.

1. On pelican.dev, sign in and connect GitHub.
2. Create the plugin: title **MCP Bridge**, slug `mcp-bridge`, category *API extensions* (also *Developer tools*, *Automation*), license GPL-3.0, repository `https://github.com/Estcool9/pelican-mcp-universal`, branch `hub`, documentation: this repository's README. Free.
3. Add screenshots on the website (approval, connected applications, consent, permissions).
4. Sync a version from the `hub` branch commit, then submit it for review with a changelog.
5. Check that it appears in https://pelican.dev/plugins before saying it is published. The `update_url` answers only once the listing exists.

Listing text:

> An MCP server built into your Panel. Connect Claude, ChatGPT or another agent with OAuth. Read-only by default; changes need your approval in the Panel unless you turn on automatic approval. No API key, no terminal, no extra service.

CI updates the `hub` branch after a green run on `main`.
