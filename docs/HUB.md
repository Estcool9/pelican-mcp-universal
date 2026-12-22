# Publishing MCP Bridge on the Pelican Hub

Not done yet. It needs the author's Hub account.

Prepared: the `hub` branch (the plugin at repository root, as the Hub scans a whole branch), `scripts/check-hub.sh`, the release ZIP, the listing below.

1. On pelican.dev, sign in and connect GitHub.
2. Create the plugin: title **MCP Bridge**, slug `mcp-bridge`, category *API extensions* (also *Developer tools*, *Automation*), license GPL-3.0, repository `https://github.com/Estcool9/pelican-mcp-universal`, branch `hub`, documentation: this repository's README. Free.
3. Add screenshots on the website (the approval page).
4. Sync a version from the `hub` branch commit, then submit it for review with a changelog.
5. Check that it appears in https://pelican.dev/plugins before saying it is published. The `update_url` answers only once the listing exists.

Listing text:

> Let an AI agent use your Panel plugins safely. MCP Bridge adds a small API for Pelican MCP Universal: Minecraft Modrinth, Subdomains, User Creatable Servers and more. Read-only by default; every change is approved by you in the Panel. Pair the server with one command: no Panel API key needed. No core edits, no database tables. Requires the free, open-source MCP server.

CI updates the `hub` branch after a green run on `main`.
