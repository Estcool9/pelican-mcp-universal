<?php

namespace Estcool9\McpBridge;

use App\Facades\Activity;
use App\Models\Server;
use App\Models\User;
use Estcool9\McpBridge\Adapters\Adapter;
use Estcool9\McpBridge\Adapters\Core;
use Estcool9\McpBridge\Adapters\Files;
use Estcool9\McpBridge\Models\Grant;
use Illuminate\Support\Facades\Validator;

/** The one path to an adapter action, shared by the bridge API and the MCP endpoint. */
class Gateway
{
    /** What an application with automatic approval may do without asking. Everything else still waits. */
    private const AUTOMATIC = [
        'core.create', 'core.start', 'core.stop', 'core.restart', 'core.file_write', 'core.file_rename', 'core.settings', 'core.limits',
        'core.backup_create', 'core.database_create', 'modrinth.install', 'modrinth.update',
    ];

    public function __construct(private Approvals $approvals) {}

    /** @return Adapter[] */
    public function adapters(): array
    {
        return array_map(fn (string $class) => app($class), config('mcp-bridge.adapters'));
    }

    /** The MCP endpoint also offers the Panel itself; the bridge API keeps the plugin adapters only. */
    public function mcpAdapters(): array
    {
        return [app(Core::class), ...$this->adapters()];
    }

    public function permitted(User $user, array $action, Server $server): bool
    {
        return collect($action['permissions'] ?? [])->every(fn ($permission) => $user->can($permission, $server));
    }

    /**
     * Runs a read, or a write that a human approved. A write without approval_id only creates the request.
     *
     * @param  array<string, mixed>  $params
     * @param  ?int  $agent  OAuth grant asking; an approval only works for the grant that requested it
     * @return array{pending: array<string, mixed>}|array{result: array<string, mixed>}
     */
    public function run(Adapter $adapter, string $name, array $params, User $user, ?Server $server, ?string $approvalId, ?int $agent = null, ?string $agentName = null): array
    {
        $status = $adapter->status();
        if (!in_array($status, ['ready', 'untested'], true)) {
            throw new Refused("Plugin {$adapter->pluginId} is $status.", 409);
        }

        $action = $adapter->actions()[$name] ?? throw new Refused('Unknown action.', 404);
        if ((($action['scope'] ?? $adapter->scope) === 'server') !== ($server !== null)) {
            throw new Refused($server ? 'This action is not a server action.' : 'This action needs a server.');
        }
        if (isset($action['user_can']) && !$user->can($action['user_can'])) {
            throw new Refused('Your account is not allowed to do that on this Panel.', 403);
        }
        if ($server && !$this->permitted($user, $action, $server)) {
            throw new Refused('You do not have the server permissions this action needs.', 403);
        }

        $rules = collect($action['params'] ?? [])->map(fn ($p) => $p[0])->all();
        if ($unknown = array_diff(array_keys($params), array_keys($rules))) {
            throw new Refused('Unknown parameter: ' . implode(', ', $unknown));
        }
        Validator::make($params, $rules)->validate();

        $full = "{$adapter->id}.$name";
        if (!($action['write'] ?? false)) {
            if (!Policy::allowsRead($full)) {
                throw new Refused("The Panel administrator has turned off $full.", 403);
            }

            return ['result' => $adapter->run($name, $params, $user, $server)];
        }

        if ($status !== 'ready') {
            throw new Refused("Plugin version {$adapter->pluginVersion()} was not tested with this bridge: changes are disabled.", 403);
        }
        if (!Policy::allows($full)) {
            throw new Refused("The Panel administrator has not enabled $full.", 403);
        }

        // A password may only be copied between servers this application was given.
        if ($full === 'core.file_write' && $agent !== null) {
            $grant = Grant::findOrFail($agent);
            foreach (Core::referenced($server, json_encode($params)) as $database) {
                if (!$grant->allServers() && !in_array($database->server->uuid, $grant->servers, true)) {
                    throw new Refused("This app was not given the server of {$database->database}.", 403);
                }
            }
        }

        if (!$approvalId) {
            $plan = $adapter->preview($name, $params, $user, $server);

            if ($agent === null || !in_array($full, self::AUTOMATIC, true) || !Grant::whereKey($agent)->value('auto_approve')) {
                return ['pending' => $this->approvals->create($user->id, $server?->uuid, $full, $params, $plan['params'], $plan['preview'], $agent, $agentName)];
            }
            $approval = ['id' => 'automatic'] + $plan;
        } else {
            $approval = $this->approvals->consume($approvalId, $user->id, $server?->uuid, $full, $params, $agent);
        }
        $result = $adapter->run($name, $approval['params'], $user, $server);
        // A deleted server cannot be the subject of its own log line.
        $this->audit($full, $server?->exists ? $server : null, $approval, $result);

        return ['result' => $result];
    }

    /**
     * Puts a file back the way it was before one change in the history, with the user's own permissions.
     *
     * @param  string[]  $undo  as recorded by audit()
     */
    public function undo(array $undo, User $user, Server $server): void
    {
        [$kind, $from] = $undo;
        $files = app(Files::class);
        [$name, $params] = match ($kind) {
            'restore' => ['file_write', ['path' => $undo[2], 'content' => $files->raw($server, $from)]],
            'remove' => ['file_delete', ['path' => $from]],
            'move' => ['file_rename', ['path' => $from, 'to' => $undo[2]]],
        };
        if (!$this->permitted($user, app(Core::class)->actions()[$name], $server)) {
            throw new Refused('You do not have the server permissions this needs.', 403);
        }
        $plan = $files->preview($name, $params, $user, $server);
        $this->audit("core.$name", $server, ['id' => 'undo'] + $plan, $files->run($name, $plan['params'], $user, $server));
    }

    public function audit(string $action, ?Server $server, array $approval, array $result = []): void
    {
        $path = fn (string $key) => ltrim($result[$key], '/');
        $undo = match (true) {
            $action === 'core.file_write' && isset($result['previous_version']) => ['restore', $path('previous_version'), $path('written')],
            $action === 'core.file_write' && isset($result['written']) => ['remove', $path('written')],
            $action === 'core.file_delete' && isset($result['recover_from']) => ['move', $path('recover_from'), $path('deleted')],
            $action === 'core.file_rename' && isset($result['renamed']) => ['move', $path('to'), $path('renamed')],
            default => null,
        };
        $log = Activity::event('mcp-bridge:' . str_replace('.', '-', $action))->property('params', Text::short($approval['preview'] ?: $approval['params']))->property('approval', $approval['id'])
            ->property('server', $server?->uuid)->property('undo', $undo);
        ($server ? $log->subject($server) : $log)->log();
    }
}
