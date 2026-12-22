<?php

namespace Estcool9\McpBridge\Http;

use App\Facades\Activity;
use App\Models\Plugin;
use App\Models\Server;
use Estcool9\McpBridge\Adapters\Adapter;
use Estcool9\McpBridge\Approvals;
use Estcool9\McpBridge\Policy;
use Estcool9\McpBridge\Refused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;

class BridgeController extends Controller
{
    private const MAX_BODY = 131072;

    public function __construct(private Approvals $approvals) {}

    public function capabilities(Request $request): JsonResponse
    {
        $server = $this->server($request);
        $user = $request->user();

        $adapters = [];
        foreach ($this->adapters() as $adapter) {
            $status = $adapter->status();
            $actions = [];
            foreach (in_array($status, ['ready', 'untested'], true) ? $adapter->actions() : [] as $name => $action) {
                $write = $action['write'] ?? false;
                $actions[] = [
                    'name' => $name,
                    'description' => $action['description'],
                    'write' => $write,
                    'allowed' => (!$write || ($status === 'ready' && Policy::allows("{$adapter->id}.$name")))
                        && (!$server || $this->permitted($request, $action, $server)),
                    'params' => collect($action['params'] ?? [])->map(fn ($p) => ['required' => str_starts_with($p[0], 'required'), 'description' => $p[1], 'type' => $this->type($p[0])]),
                ];
            }
            $adapters[] = ['id' => $adapter->id, 'plugin' => $adapter->pluginId, 'plugin_version' => $adapter->pluginVersion(), 'adapter_version' => $adapter->version, 'status' => $status, 'scope' => $adapter->scope, 'actions' => $actions];
        }

        return new JsonResponse([
            'bridge_version' => Plugin::find('mcp-bridge')?->version,
            'panel_version' => config('app.version'),
            'plugin_api_version' => Plugin::SUPPORTED_API_VERSION,
            'write_actions' => (string) config('mcp-bridge.actions'),
            'approval_url' => route('mcp-bridge.approvals'),
            'adapters' => $adapters,
            // The full plugin list is administrator information.
            'plugins' => $user->isAdmin() ? Plugin::all()->map(fn (Plugin $p) => ['id' => $p->id, 'name' => $p->name, 'version' => $p->version, 'status' => $p->status->value])->values() : null,
        ]);
    }

    public function servers(Request $request): JsonResponse
    {
        return new JsonResponse(['servers' => $request->user()->accessibleServers()->get()->map(fn (Server $s) => [
            'id' => $s->uuid_short, 'uuid' => $s->uuid, 'name' => $s->name, 'suspended' => $s->isSuspended(),
        ])->values()]);
    }

    // The Server type hint is what makes Laravel resolve {server} before the access middleware.
    public function serverCapabilities(Request $request, Server $server): JsonResponse
    {
        return $this->capabilities($request);
    }

    public function serverRun(Request $request, Server $server): JsonResponse
    {
        return $this->run($request);
    }

    public function run(Request $request): JsonResponse
    {
        $input = $this->input($request, ['adapter' => 'required|string|max:40', 'action' => 'required|string|max:40', 'params' => 'nullable|array', 'approval_id' => 'nullable|uuid']);
        $server = $this->server($request);
        $user = $request->user();

        $adapter = collect($this->adapters())->firstWhere('id', $input['adapter']) ?? throw new Refused('Unknown adapter.', 404);
        $status = $adapter->status();
        if (!in_array($status, ['ready', 'untested'], true)) {
            throw new Refused("Plugin {$adapter->pluginId} is $status.", 409);
        }

        $action = $adapter->actions()[$input['action']] ?? throw new Refused('Unknown action.', 404);
        if (($adapter->scope === 'server') !== ($server !== null)) {
            throw new Refused($server ? 'This action is not a server action.' : 'This action needs a server.');
        }
        if ($server && !$this->permitted($request, $action, $server)) {
            throw new Refused('You do not have the server permissions this action needs.', 403);
        }

        $rules = collect($action['params'] ?? [])->map(fn ($p) => $p[0])->all();
        $params = $input['params'] ?? [];
        if ($unknown = array_diff(array_keys($params), array_keys($rules))) {
            throw new Refused('Unknown parameter: ' . implode(', ', $unknown));
        }
        Validator::make($params, $rules)->validate();

        $name = "{$adapter->id}.{$input['action']}";
        if (!($action['write'] ?? false)) {
            return new JsonResponse($adapter->run($input['action'], $params, $user, $server));
        }

        if ($status !== 'ready') {
            throw new Refused("Plugin version {$adapter->pluginVersion()} was not tested with this bridge: changes are disabled.", 403);
        }
        if (!Policy::allows($name)) {
            throw new Refused("The Panel administrator has not enabled $name (MCP_BRIDGE_ACTIONS).", 403);
        }

        if (empty($input['approval_id'])) {
            $plan = $adapter->preview($input['action'], $params, $user, $server);

            return $this->pending($this->approvals->create($user->id, $server?->uuid, $name, $params, $plan['params'], $plan['preview']));
        }

        $approval = $this->approvals->consume($input['approval_id'], $user->id, $server?->uuid, $name, $params);
        $result = $adapter->run($input['action'], $approval['params'], $user, $server);
        $this->audit($name, $server, $approval);

        return new JsonResponse($result);
    }

    /** Approval for an operation the MCP server performs through the core API. */
    public function requestApproval(Request $request): JsonResponse
    {
        $input = $this->input($request, ['action' => 'required|string|regex:/^core\.[a-z_]{1,30}$/', 'server' => 'nullable|uuid', 'params' => 'required|array']);
        $server = $this->visible($request, $input['server'] ?? null);

        if (!Policy::allows($input['action'])) {
            throw new Refused("The Panel administrator has not enabled {$input['action']} (MCP_BRIDGE_ACTIONS).", 403);
        }

        return $this->pending($this->approvals->create($request->user()->id, $server?->uuid, $input['action'], $input['params'], $input['params'], $input['params']));
    }

    public function approval(Request $request, string $approval): JsonResponse
    {
        $found = $this->approvals->find($approval, $request->user()->id);

        return new JsonResponse(['approval_id' => $found['id'], 'status' => $found['status'], 'expires_at' => $found['expires_at']]);
    }

    public function consume(Request $request, string $approval): JsonResponse
    {
        $input = $this->input($request, ['action' => 'required|string|regex:/^core\.[a-z_]{1,30}$/', 'server' => 'nullable|uuid', 'params' => 'required|array']);
        $server = $this->visible($request, $input['server'] ?? null);
        $used = $this->approvals->consume($approval, $request->user()->id, $server?->uuid, $input['action'], $input['params']);
        $this->audit($input['action'], $server, $used);

        return new JsonResponse(['approved' => true]);
    }

    /** @return Adapter[] */
    private function adapters(): array
    {
        return array_map(fn (string $class) => app($class), config('mcp-bridge.adapters'));
    }

    private function server(Request $request): ?Server
    {
        $server = $request->route()->parameter('server');

        return $server instanceof Server ? $server : null;
    }

    private function visible(Request $request, ?string $uuid): ?Server
    {
        if (!$uuid) {
            return null;
        }

        return $request->user()->accessibleServers()->where('servers.uuid', $uuid)->first()
            ?? throw new Refused('Server not found.', 404);
    }

    private function permitted(Request $request, array $action, Server $server): bool
    {
        return collect($action['permissions'] ?? [])->every(fn ($permission) => $request->user()->can($permission, $server));
    }

    /** @return array<string, mixed> */
    private function input(Request $request, array $rules): array
    {
        if (strlen($request->getContent()) > self::MAX_BODY) {
            throw new Refused('Request body too large.', 413);
        }

        return $request->validate($rules);
    }

    private function type(string $rules): string
    {
        return match (true) {
            str_contains($rules, 'integer') => 'integer',
            str_contains($rules, 'array') => 'object',
            default => 'string',
        };
    }

    private function pending(array $approval): JsonResponse
    {
        return new JsonResponse([
            'approval_required' => true,
            'approval_id' => $approval['id'],
            'approval_url' => route('mcp-bridge.approvals'),
            'expires_at' => $approval['expires_at'],
            'preview' => $approval['preview'],
        ], 202);
    }

    private function audit(string $action, ?Server $server, array $approval): void
    {
        $log = Activity::event('mcp-bridge:' . str_replace('.', '-', $action))->property('params', $approval['params'])->property('approval', $approval['id']);
        ($server ? $log->subject($server) : $log)->log();
    }
}
