<?php

namespace Estcool9\McpBridge\Adapters;

use App\Enums\SubuserPermission as P;
use App\Models\Database;
use App\Models\Server;
use App\Models\User;
use App\Services\Databases\DeployServerDatabaseService;
use App\Repositories\Daemon\DaemonServerRepository;
use App\Services\Backups\InitiateBackupService;
use App\Services\Servers\ReinstallServerService;
use App\Services\Servers\ServerDeletionService;
use Estcool9\McpBridge\Refused;
use Estcool9\McpBridge\Text;

/**
 * The Panel itself, through the same services as its own pages. Each action names the tool it belongs
 * to, the permission category shown to humans, and the Panel permissions it needs.
 */
class Core extends Adapter
{
    public string $id = 'core';

    public string $pluginId = 'pelican';

    public function __construct(private Files $files, private Provisioning $provisioning, private Diagnosis $diagnosis) {}

    public function actions(): array
    {
        $a = fn (string $tool, string $group, string $description, array $permissions = [], array $params = [], bool $write = false, array $more = []) => compact('tool', 'group', 'description', 'permissions', 'params', 'write') + $more;
        $path = ['path' => ['required|string|max:400', 'Path inside the server folder']];
        $any = ['any_state' => true];

        return [
            'status' => $a('get_server', 'Server information', 'State, resources, limits, address, egg and variables', more: $any),
            'backups' => $a('list_backups', 'Backups', 'List backups', [P::BackupRead], more: $any),
            'diagnose' => $a('diagnose_server', 'Console', 'Diagnose: state, resources, recent errors and likely causes. Start here when something is broken', [P::WebsocketConnect], more: $any),
            'console' => $a('get_console', 'Console', 'Last lines of the game server console or of the install log', [P::WebsocketConnect], [
                'lines' => ['nullable|integer|min:1|max:200', 'Number of lines, default 50'],
                'errors_only' => ['nullable|boolean', 'Only error and warning lines'],
                'source' => ['nullable|in:console,install', '"console" (default) or "install"'],
            ], more: $any),
            'command' => $a('send_console_command', 'Console', 'Send one command to the game server console (not a system shell) and return what it printed', [P::ControlConsole], [
                'command' => ['required|string|max:500|regex:/^[^\r\n]+$/', 'One console command'],
            ], true),

            'files' => $a('list_files', 'Read files', 'List a folder, or search file names under it', [P::FileRead], [
                'path' => ['nullable|string|max:400', 'Folder, default the root'],
                'search' => ['nullable|string|min:2|max:100', 'Part of a file name'],
                'page' => ['nullable|integer|min:1|max:1000', '50 entries per page'],
            ]),
            'read' => $a('read_file', 'Read files', 'Read a text file, secrets masked', [P::FileReadContent], $path + [
                'from_line' => ['nullable|integer|min:1', 'First line, default 1'],
                'lines' => ['nullable|integer|min:1|max:500', 'Default 200'],
            ]),
            'file_write' => $a('edit_file', 'Change files', 'Change or create a text file. The user sees the diff; the old version is kept in .mcp-backups. {{shared_secret}} becomes one secret shared by all servers of the same owner (e.g. Velocity forwarding.secret and Paper proxies.velocity.secret), {{db_password:name}} a database password (quote it in YAML); you never see either', [P::FileReadContent, P::FileUpdate], $path + [
                'edits' => ['nullable|array|min:1|max:20', 'Replacements in the current file; each "find" must occur exactly once', ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['find' => ['type' => 'string'], 'replace' => ['type' => 'string']], 'required' => ['find', 'replace']]]],
                'content' => ['nullable|string|max:200000', 'Whole new content, instead of edits (new files)'],
            ], true),
            'file_rename' => $a('rename_file', 'Change files', 'Rename or move a file or folder', [P::FileUpdate], $path + ['to' => ['required|string|max:400', 'New path']], true),
            'file_delete' => $a('delete_file', 'Delete files', 'Delete a file or folder: moved to .mcp-trash, permanent only for what is already there', [P::FileDelete], $path, true),

            'start' => $a('power_server', 'Start and stop', 'Start the server', [P::ControlStart], write: true, more: ['verb' => 'start']),
            'stop' => $a('power_server', 'Start and stop', 'Stop the server', [P::ControlStop], write: true, more: ['verb' => 'stop']),
            'restart' => $a('power_server', 'Start and stop', 'Restart the server', [P::ControlRestart], write: true, more: ['verb' => 'restart']),
            'kill' => $a('power_server', 'Start and stop', 'Force stop the server', [P::ControlStop], write: true, more: ['verb' => 'kill'] + $any),
            'backup_create' => $a('create_backup', 'Backups', 'Create a backup', [P::BackupCreate], ['name' => ['nullable|string|max:100', 'Backup name']], true),

            'databases' => $a('list_databases', 'Databases', 'List the databases of a server: host, name and user, never the password', [P::DatabaseRead], more: $any),
            'database_create' => $a('create_database', 'Databases', 'Create a database for a server. Any server of the same owner can use it: in a config file write {{db_password:<full database name>}} where the password goes, the Panel fills it in', [P::DatabaseCreate], [
                'name' => ['required|string|alpha_dash|min:3|max:30', 'Database name, the Panel adds a prefix'],
            ], true),

            // Each field is checked against its own Panel permission in the preview.
            'settings' => $a('update_server', 'Configuration', 'Change name, description or startup variables', [], [
                'name' => ['nullable|string|min:1|max:255', 'New name'],
                'description' => ['nullable|string|max:500', 'New description'],
                'variables' => ['nullable|array|max:40', 'Startup variables: {"ENV_NAME": "value"}', ['type' => 'object']],
            ], true),
            'limits' => $a('set_server_limits', 'Configuration', 'Change memory, CPU or disk limits (administrators)', ['update'], [
                'memory_mb' => ['nullable|integer|min:0', '0 = unlimited'],
                'cpu_percent' => ['nullable|integer|min:0', '100 = one core, 0 = unlimited'],
                'disk_mb' => ['nullable|integer|min:0', '0 = unlimited'],
            ], true),

            'options' => $a('list_deploy_options', 'Creation and installation', 'Eggs, nodes with free capacity, or the variables and images of one egg', [], [
                'egg' => ['nullable|string|max:100', 'Egg id or name, for its variables'],
                'search' => ['nullable|string|max:100', 'Part of an egg name or tag'],
            ], more: ['scope' => 'account', 'user_can' => 'create server']),
            'create' => $a('create_server', 'Creation and installation', 'Create and install a new server, owned by the user. This app then gets access to it', [], [
                'name' => ['required|string|min:1|max:255', 'Server name'],
                'egg' => ['required|string|max:100', 'Egg id or name from list_deploy_options'],
                'memory_mb' => ['required|integer|min:0', 'Memory in MB'],
                'cpu_percent' => ['required|integer|min:0', '100 = one core'],
                'disk_mb' => ['required|integer|min:0', 'Disk in MB'],
                'node' => ['nullable|string|max:100', 'Node id or name, default the first with room'],
                'port' => ['nullable|integer|min:1|max:65535', 'Default the first free allocation'],
                'variables' => ['nullable|array|max:40', 'Egg variables, e.g. {"MINECRAFT_VERSION": "1.21.11"}', ['type' => 'object']],
                'image' => ['nullable|string|max:255', 'Docker image of the egg, by name or value'],
                'start' => ['nullable|boolean', 'Start once installed, default false'],
            ], true, ['scope' => 'account', 'user_can' => 'create server']),
            'reinstall' => $a('reinstall_server', 'Creation and installation', 'Run the install script again; it may overwrite server files', [P::SettingsReinstall], write: true, more: $any),
            'delete' => $a('delete_server', 'Creation and installation', 'Permanently delete the server and its files', ['delete'], write: true, more: $any),
        ];
    }

    public function status(): string
    {
        return 'ready';
    }

    public function pluginVersion(): ?string
    {
        return config('app.version');
    }

    public function preview(string $action, array $params, User $user, ?Server $server): array
    {
        return match ($action) {
            'file_write', 'file_rename', 'file_delete' => $this->files->preview($action, $params, $user, $server),
            'settings', 'limits', 'create' => $this->provisioning->preview($action, $params, $user, $server),
            'delete' => ['params' => [], 'preview' => ['delete_server' => $server->name, 'id' => $server->uuid_short, 'warning' => 'Permanent: the server, its files and databases are removed.', 'backups' => $server->backups()->count()]],
            'reinstall' => ['params' => [], 'preview' => ['reinstall' => $server->name, 'warning' => 'The install script of the egg runs again and may overwrite files. Make a backup first.']],
            'database_create' => ['params' => $params, 'preview' => ['server' => $server->name, 'create_database' => $params['name']]],
            default => parent::preview($action, $params, $user, $server),
        };
    }

    public function run(string $action, array $params, User $user, ?Server $server): array
    {
        return match ($action) {
            'status' => $this->diagnosis->summary($user, $server),
            'diagnose' => $this->diagnosis->diagnose($user, $server),
            'console' => $this->diagnosis->console($server, (int) ($params['lines'] ?? 50), (bool) ($params['errors_only'] ?? false), $params['source'] ?? 'console'),
            'command' => $this->diagnosis->command($server, $params['command']),
            'files', 'read', 'file_write', 'file_rename', 'file_delete' => $this->files->run($action, $params, $user, $server),
            'databases' => ['databases' => $server->databases()->with('host')->get()->map(fn (Database $d) => $this->database($d))->all(), 'limit' => $server->database_limit],
            'database_create' => ['created' => $this->database(app(DeployServerDatabaseService::class)->handle($server, ['database' => $params['name'], 'remote' => '%']))],
            'options', 'create', 'settings', 'limits' => $this->provisioning->run($action, $params, $user, $server),
            'backups' => ['backups' => $server->backups()->latest()->limit(20)->get()->map(fn ($b) => ['uuid' => $b->uuid, 'name' => $b->name, 'bytes' => $b->bytes, 'successful' => $b->is_successful, 'created_at' => $b->created_at?->toIso8601String()])->all()],
            'backup_create' => $this->backup($server, $params['name'] ?? null),
            'reinstall' => $this->reinstall($server),
            'delete' => $this->delete($server),
            default => $this->power($server, $action),
        };
    }

    /** @return array<string, mixed> */
    private function database(Database $database): array
    {
        return ['name' => $database->database, 'username' => $database->username, 'host' => $database->host->host, 'port' => $database->host->port];
    }

    private function backup(Server $server, ?string $name): array
    {
        $backup = app(InitiateBackupService::class)->handle($server, $name);

        return ['backup_started' => $backup->uuid, 'name' => $backup->name, 'next' => 'list_backups shows when it succeeded.'];
    }

    private function reinstall(Server $server): array
    {
        app(ReinstallServerService::class)->handle($server);

        return ['reinstall_started' => true, 'next' => 'get_server shows the install status; get_console with source "install" shows its log.'];
    }

    private function delete(Server $server): array
    {
        $name = $server->name;
        app(ServerDeletionService::class)->handle($server);

        return ['deleted' => $name];
    }

    /** Sends the signal, then waits a little for the state that should follow. */
    private function power(Server $server, string $signal): array
    {
        $daemon = app(DaemonServerRepository::class)->setServer($server);
        if (!$daemon->power($signal)->successful()) {
            $this->refuse('The node refused the power signal.', 502);
        }
        $wanted = in_array($signal, ['start', 'restart'], true) ? 'running' : 'offline';
        if ($signal === 'restart') {
            sleep(2);
        }
        $state = 'unknown';
        for ($i = 0; $i < 8; $i++) {
            sleep(1);
            $state = $daemon->getDetails()['state'] ?? 'unknown';
            if ($state === $wanted) {
                break;
            }
        }

        return ['sent' => $signal, 'state' => $state, 'console' => $this->diagnosis->tail($server, 10)]
            + ($state === $wanted ? [] : ['next' => "Not $wanted yet. Check again with get_server, or diagnose_server if it stays so."]);
    }

    /** @return string */
    public static function mask(Server $server, string $text): string
    {
        $secrets = $server->variables()->get()->filter(fn ($v) => Text::secretName($v->env_variable))->map(fn ($v) => (string) ($v->server_value ?? $v->default_value))->all();
        // What the placeholders write must never be read back, whatever line or file it ends up on.
        $passwords = Database::whereHas('server', fn ($q) => $q->where('owner_id', $server->owner_id))->get()->map(fn (Database $d) => (string) $d->password)->all();

        return Text::redact($text, [...$secrets, ...$passwords, self::sharedSecret($server)]);
    }

    /** One per server owner, the same in every file, derived so that nothing has to be stored. */
    public static function sharedSecret(Server $server): string
    {
        return substr(hash_hmac('sha256', "mcp-bridge:shared:{$server->owner_id}", (string) config('app.key')), 0, 32);
    }

    /** @return Database[] the databases named by {{db_password:...}} in a text, only of this owner's servers */
    public static function referenced(Server $server, string $text): array
    {
        preg_match_all('/\{\{db_password:([\w\-]+)\}\}/', $text, $matches);

        return array_map(fn (string $name) => Database::where('database', $name)->whereHas('server', fn ($q) => $q->where('owner_id', $server->owner_id))->first()
            ?? throw new Refused("No database \"$name\" among the servers of this owner.", 404), array_unique($matches[1]));
    }

    /** Puts the secrets in, at the moment of writing. */
    public static function fill(Server $server, User $user, string $text): string
    {
        foreach (self::referenced($server, $text) as $database) {
            $user->can(P::DatabaseViewPassword, $database->server) || throw new Refused('You may not use the password of that database.', 403);
            $text = str_replace("{{db_password:{$database->database}}}", $database->password, $text);
        }

        return str_replace('{{shared_secret}}', self::sharedSecret($server), $text);
    }
}
