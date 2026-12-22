<?php

namespace Estcool9\McpBridge\Adapters;

use App\Exceptions\Service\Deployment\NoViableAllocationException;
use App\Exceptions\Service\Deployment\NoViableNodeException;
use App\Models\Egg;
use App\Models\Server;
use App\Models\User;
use Boy132\UserCreatableServers\Models\UserResourceLimits;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

class UserCreatableServers extends Adapter
{
    public string $id = 'user_servers';

    public string $pluginId = 'user-creatable-servers';

    public string $scope = 'account';

    public string $min = '1.1.2';

    public string $below = '1.3.0';

    public function actions(): array
    {
        $amount = ['required|integer|min:0|max:100000000', 'CPU in %, memory and disk in the Panel unit; 0 = unlimited where allowed'];

        return [
            'options' => ['description' => 'Your quota, what is left and the eggs you may use', 'params' => ['egg_id' => ['nullable|integer', 'Show this egg\'s editable variables']]],
            'create' => ['description' => 'Create a server within your quota', 'write' => true, 'params' => ['name' => ['required|string|min:1|max:191', 'Server name'], 'egg_id' => ['required|integer', 'From options'], 'cpu' => $amount, 'memory' => $amount, 'disk' => $amount, 'variables' => ['nullable|array|max:50', 'Editable egg variables, name => value']]],
        ];
    }

    public function preview(string $action, array $params, User $user, ?Server $server): array
    {
        [$limits, $egg, $variables] = $this->checked($params, $user);

        return ['params' => $params, 'preview' => [
            'name' => $params['name'], 'egg' => $egg->name, 'cpu' => (int) $params['cpu'], 'memory' => (int) $params['memory'], 'disk' => (int) $params['disk'],
            'variables' => $variables, 'starts_after_install' => true,
        ]];
    }

    public function run(string $action, array $params, User $user, ?Server $server): array
    {
        if ($action === 'options') {
            $limits = $this->limits($user);
            $egg = empty($params['egg_id']) ? null : $this->eggs()->firstWhere('id', (int) $params['egg_id']);

            return [
                'quota' => $limits->only(['cpu', 'memory', 'disk', 'server_limit']),
                'left' => ['cpu' => $limits->getCpuLeft(), 'memory' => $limits->getMemoryLeft(), 'disk' => $limits->getDiskLeft()],
                'servers' => $user->servers()->count(),
                'eggs' => $this->eggs()->take(100)->map(fn (Egg $e) => ['egg_id' => $e->id, 'name' => $e->name])->values(),
                'variables' => $egg?->variables->where('user_editable', true)->map(fn ($v) => ['name' => $v->env_variable, 'default' => $v->default_value, 'rules' => $v->rules])->values(),
                'allocation' => 'Chosen automatically by the plugin from nodes tagged: ' . config('user-creatable-servers.deployment_tags'),
                'note' => '0 in quota means unlimited.',
            ];
        }

        // One creation at a time per user, so two requests cannot both fit under the quota.
        return Cache::lock("mcp-bridge:user-servers:{$user->id}", 60)->block(10, function () use ($params, $user) {
            [$limits, $egg, $variables] = $this->checked($params, $user);

            try {
                $server = $limits->createServer($params['name'], $egg, (int) $params['cpu'], (int) $params['memory'], (int) $params['disk'], $variables);
            } catch (NoViableNodeException) {
                $this->refuse('No node can host this server.', 409);
            } catch (NoViableAllocationException) {
                $this->refuse('No free allocation matches the plugin settings.', 409);
            }

            if (!$server) {
                $this->refuse('Quota exceeded.', 403);
            }

            return ['created' => ['uuid' => $server->uuid, 'identifier' => $server->uuid_short, 'name' => $server->name]];
        });
    }

    private function limits(User $user): UserResourceLimits
    {
        return UserResourceLimits::where('user_id', $user->id)->first()
            ?? $this->refuse('Your account has no server creation quota.', 403);
    }

    private function eggs()
    {
        $allowed = array_filter(explode(',', (string) config('user-creatable-servers.allowed_eggs')));

        return Egg::query()->when($allowed, fn ($q) => $q->whereIn('id', $allowed))->orderBy('name')->get();
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{0: UserResourceLimits, 1: Egg, 2: array<string, string>}
     */
    private function checked(array $params, User $user): array
    {
        $limits = $this->limits($user);
        // createServer() does not check the allowed list itself; only the plugin's form does.
        $egg = $this->eggs()->firstWhere('id', (int) $params['egg_id'])
            ?? $this->refuse('That egg is not allowed for user created servers.', 403);

        $editable = $egg->variables->where('user_editable', true)->keyBy('env_variable');
        $variables = [];
        foreach ($params['variables'] ?? [] as $name => $value) {
            $variable = $editable->get($name) ?? $this->refuse("Variable $name is not editable on this egg.", 403);
            if (Validator::make(['value' => $value], ['value' => $variable->rules])->fails()) {
                $this->refuse("Invalid value for $name.");
            }
            $variables[$name] = (string) $value;
        }

        if (!$limits->canCreateServer((int) $params['cpu'], (int) $params['memory'], (int) $params['disk'])) {
            $this->refuse('Quota exceeded.', 403);
        }

        return [$limits, $egg, $variables];
    }
}
