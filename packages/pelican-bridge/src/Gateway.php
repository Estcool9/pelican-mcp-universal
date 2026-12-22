<?php

namespace Estcool9\McpBridge;

use App\Facades\Activity;
use App\Models\Server;
use App\Models\User;
use Estcool9\McpBridge\Adapters\Adapter;
use Estcool9\McpBridge\Adapters\Core;
use Illuminate\Support\Facades\Validator;

/** The one path to an adapter action, shared by the bridge API and the MCP endpoint. */
class Gateway
{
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

        if (!$approvalId) {
            $plan = $adapter->preview($name, $params, $user, $server);

            return ['pending' => $this->approvals->create($user->id, $server?->uuid, $full, $params, $plan['params'], $plan['preview'], $agent, $agentName)];
        }

        $approval = $this->approvals->consume($approvalId, $user->id, $server?->uuid, $full, $params, $agent);
        $result = $adapter->run($name, $approval['params'], $user, $server);
        // A deleted server cannot be the subject of its own log line.
        $this->audit($full, $server?->exists ? $server : null, $approval);

        return ['result' => $result];
    }

    public function audit(string $action, ?Server $server, array $approval): void
    {
        $log = Activity::event('mcp-bridge:' . str_replace('.', '-', $action))->property('params', Text::short($approval['preview'] ?: $approval['params']))->property('approval', $approval['id']);
        ($server ? $log->subject($server) : $log)->log();
    }
}
