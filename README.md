# Pelican MCP Universal

Let an AI agent (Claude, ChatGPT, any MCP client) look after your [Pelican](https://pelican.dev) Panel: **read-only by default**, changes approved by a human unless you turn on automatic approval.

## Install: one plugin

Import **MCP Bridge** in Admin > Plugins, enable MCP on its **AI agents (MCP)** page, add `https://<your panel>/mcp-bridge/mcp` to your AI client and sign in. No API key, no terminal, no other service. Full steps: [plugin README](packages/pelican-bridge/README.md).

| Part | What it is | License |
|---|---|---|
| [`packages/pelican-bridge`](packages/pelican-bridge) | "MCP Bridge", the Pelican plugin with the built-in MCP server | GPL-3.0 |
| [`packages/mcp-server`](packages/mcp-server) | Optional standalone MCP server (stdio or HTTP) using a Client API key | MIT |

With the plugin alone an agent can diagnose, read and change files, use the game console, control, configure, create and delete servers, within your Panel permissions and with your approval for every change unless you turn on automatic approval. Status: 0.7.0. The Bridge is **not yet published on the Pelican Hub**.

The rest of this page is about the **optional standalone server**.

## Standalone server: quick start

1. Install MCP Bridge on the Panel ([instructions](packages/pelican-bridge/README.md)). Optional: without it you keep server, file, power and backup tools.
2. In the Panel, create a Client API key (Profile > API Keys), ideally with a dedicated account that only has the servers the agent needs. A key carries all the rights of its account.
3. Get the server: `git clone https://github.com/Estcool9/pelican-mcp-universal && cd pelican-mcp-universal`
4. `cp .env.example .env`, fill it in, `chmod 600 .env`.
5. Connect your client, see below.
6. Ask the agent to run `discover_capabilities`.

### Docker (HTTP, for remote clients)

```
docker compose up -d --build
curl http://127.0.0.1:3000/healthz
```

Endpoint: `http://127.0.0.1:3000/mcp`, header `Authorization: Bearer <MCP_AUTH_TOKEN>`. Put a TLS reverse proxy in front before exposing it. One instance serves one Panel account: run one per user.

```
claude mcp add --transport http pelican https://mcp.example.com/mcp --header "Authorization: Bearer <token>"
```

### Local (stdio)

```
bun install && bun run build
```

Then in Claude Desktop (`claude_desktop_config.json`) or Cursor (`~/.cursor/mcp.json`):

```json
{
  "mcpServers": {
    "pelican": {
      "command": "node",
      "args": ["/path/to/pelican-mcp-universal/packages/mcp-server/dist/index.js"],
      "env": { "PELICAN_URL": "https://panel.example.com", "PELICAN_CLIENT_API_KEY": "..." }
    }
  }
}
```

Node 20 or newer. These files hold your key in clear text: restrict who can read them.

## Making changes

Three locks, all closed by default:

1. `PELICAN_MODE=write` on the MCP server, otherwise no change tool exists.
2. `MCP_BRIDGE_ACTIONS` on the Panel lists what may be requested.
3. The human approves each request on the Panel page. The agent receives a link and a preview and cannot approve itself.

Without the Bridge, sensitive changes use the client's confirmation prompt (MCP elicitation) and are refused if the client has none. Starting a server and creating a backup are not confirmed.

## Documentation

[Tools](docs/TOOL-DESIGN.md) · [Architecture and adding a plugin](docs/ARCHITECTURE.md) · [Security](docs/SECURITY.md) · [Compatibility](docs/COMPATIBILITY.md) · [Hub publication](docs/HUB.md) · [Roadmap](docs/ROADMAP.md) · [Contributing](CONTRIBUTING.md)

## Uninstall

`docker compose down --rmi all`, delete `.env` and the client entry, delete the API key in the Panel, then [uninstall the Bridge](packages/pelican-bridge/README.md#uninstall). No volumes or database tables are left.

## Credits

The built-in MCP server and OAuth flow are original code. [JoanFo1456/pelican-mcp](https://github.com/JoanFo1456/pelican-mcp) (GPL-3.0) showed that a Panel plugin can serve MCP itself; its design was studied, no code was copied.

The API client is adapted from [NYSebizo/pelican-mcp](https://github.com/NYSebizo/pelican-mcp) (MIT, AJXD2). See [NOTICE](NOTICE). Not affiliated with the Pelican project.
