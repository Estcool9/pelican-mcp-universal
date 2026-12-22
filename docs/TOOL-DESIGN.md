# Tools

## Built-in server (the plugin)

The [plugin README](../packages/pelican-bridge/README.md#what-an-agent-can-do) lists them. One tool per task with flat typed parameters, a fixed order, short results (last lines, 50 entries per page), and `diagnose_server` to group checks in one call. About 13 KB of schema for everything.

## Standalone server

Outputs are JSON, secrets masked, capped at 20 000 characters. Change tools exist only with `PELICAN_MODE=write`.

| Tool | Does | Confirmation |
|---|---|---|
| `discover_capabilities` | versions, APIs, plugins, adapters, allowed actions, limits (`detail`: summary/full) | none |
| `plugin_list`, `plugin_inspect`, `plugin_capabilities` | plugin status and actions, per-server permissions | none |
| `server_list`, `server_inspect` | servers, limits, live usage | none |
| `server_files_read` | list a folder, read a file | none |
| `server_backups` | list backups | none |
| `admin_overview` | servers, nodes, users, eggs (only with an Application key) | none |
| `server_power` | start, stop, restart, kill | all but start |
| `server_command` | one console line | yes |
| `server_file_change` | write or delete one file | yes |
| `server_backup_create` | new backup | none |
| `<adapter>_read` | plugin queries (`modrinth`, `subdomains`, `user_servers`, `egg_selector`, `register`) | none |
| `<adapter>_change` | plugin changes | yes, on the Panel |

Adapter tools appear only when the Bridge reports the plugin as usable and the action is allowed. The list is built when a session starts (stdio: restart the client after changing the policy).

Approval flow: a change call returns `approval_url` and a preview; the user approves; the agent repeats the same call with `approval_id`.
