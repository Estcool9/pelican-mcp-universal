<?php

namespace Estcool9\McpBridge\Adapters;

use App\Enums\SubuserPermission as P;
use App\Models\Allocation;
use App\Models\Egg;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Services\Deployment\FindViableNodesService;
use App\Services\Servers\BuildModificationService;
use App\Services\Servers\DetailsModificationService;
use App\Services\Servers\ServerCreationService;
use App\Services\Servers\StartupModificationService;
use App\Services\Servers\VariableValidatorService;
use Estcool9\McpBridge\Refused;
use Estcool9\McpBridge\Settings;
use Estcool9\McpBridge\Text;

/** Server settings, limits and creation, with the Panel's own services and validation. */
class Provisioning
{
    private const LIMITS = ['memory_mb' => 'memory', 'cpu_percent' => 'cpu', 'disk_mb' => 'disk'];

    public function preview(string $action, array $params, User $user, ?Server $server): array
    {
        return match ($action) {
            'settings' => $this->previewSettings($params, $user, $server),
            'limits' => $this->previewLimits($params, $server),
            'create' => $this->previewCreate($params, $user),
        };
    }

    public function run(string $action, array $params, User $user, ?Server $server): array
    {
        return match ($action) {
            'options' => $this->options($params, $user),
            'settings' => $this->settings($params, $user, $server),
            'limits' => $this->limits($params, $server),
            'create' => $this->create($params),
        };
    }

    private function previewSettings(array $params, User $user, Server $server): array
    {
        $changes = [];
        foreach (['name' => P::SettingsRename, 'description' => P::SettingsDescription] as $field => $permission) {
            if (isset($params[$field]) && $params[$field] !== $server->$field) {
                $user->can($permission, $server) || throw new Refused("You may not change the $field of this server.", 403);
                $changes[$field] = ['from' => $server->$field, 'to' => $params[$field]];
            }
        }
        if (!empty($params['variables'])) {
            $user->can(P::StartupUpdate, $server) || throw new Refused('You may not change the startup variables of this server.', 403);
            $variables = $server->variables()->get()->keyBy('env_variable');
            foreach ($params['variables'] as $name => $value) {
                $variable = $variables->get($name);
                if (!$variable || !$variable->user_viewable || !$variable->user_editable) {
                    throw new Refused("\"$name\" is not an editable variable of this server.");
                }
                if (!is_scalar($value)) {
                    throw new Refused("\"$name\" needs a simple value.");
                }
                $old = (string) ($variable->server_value ?? $variable->default_value);
                $hide = Text::secretName($name);
                $changes["variables.$name"] = ['from' => $hide ? Text::HIDDEN : $old, 'to' => $hide ? Text::HIDDEN : (string) $value];
            }
            // Validate the whole editable set now, so the user is not asked to approve something that will fail.
            app(VariableValidatorService::class)->setUserLevel(User::USER_LEVEL_USER)->handle($server->egg_id, $this->editable($server, $params['variables']));
        }
        $changes || throw new Refused('Nothing would change.');

        return ['params' => $params, 'preview' => ['server' => $server->name, 'changes' => $changes, 'note' => isset($params['variables']) ? 'Variables apply at the next start.' : null]];
    }

    private function settings(array $params, User $user, Server $server): array
    {
        if (isset($params['name']) || isset($params['description'])) {
            app(DetailsModificationService::class)->handle($server, [
                'external_id' => $server->external_id,
                'owner_id' => $server->owner_id,
                'name' => $params['name'] ?? $server->name,
                'description' => $params['description'] ?? $server->description,
            ]);
        }
        if (!empty($params['variables'])) {
            app(StartupModificationService::class)->setUserLevel(User::USER_LEVEL_USER)->handle($server->refresh(), ['environment' => $this->editable($server, $params['variables'])]);
        }

        return ['updated' => array_keys(array_filter($params, fn ($v) => $v !== null)), 'name' => $server->refresh()->name];
    }

    /** @return array<string, string> current editable values, with the changes on top */
    private function editable(Server $server, array $changes): array
    {
        return $server->variables()->get()->filter(fn ($v) => $v->user_editable && $v->user_viewable)
            ->mapWithKeys(fn ($v) => [$v->env_variable => (string) ($changes[$v->env_variable] ?? $v->server_value ?? $v->default_value)])->all();
    }

    private function previewLimits(array $params, Server $server): array
    {
        $changes = [];
        foreach (self::LIMITS as $param => $column) {
            if (isset($params[$param]) && (int) $params[$param] !== $server->$column) {
                $changes[$param] = ['from' => $server->$column, 'to' => (int) $params[$param]];
            }
        }
        $changes || throw new Refused('Nothing would change.');
        // Only the increase has to fit on the node.
        $extra = fn (string $param) => isset($changes[$param]) ? max(0, $changes[$param]['to'] - $changes[$param]['from']) : 0;
        if (($extra('memory_mb') || $extra('disk_mb') || $extra('cpu_percent')) && !$server->node->isViable($extra('memory_mb'), $extra('disk_mb'), $extra('cpu_percent'))) {
            throw new Refused('The node does not have that much free capacity.');
        }

        return ['params' => $params, 'preview' => ['server' => $server->name, 'changes' => $changes]];
    }

    private function limits(array $params, Server $server): array
    {
        $data = ['memory' => $server->memory, 'cpu' => $server->cpu, 'disk' => $server->disk];
        foreach (self::LIMITS as $param => $column) {
            $data[$column] = (int) ($params[$param] ?? $data[$column]);
        }
        // The service resets the feature limits that are not passed.
        $server = app(BuildModificationService::class)->handle($server, $data + [
            'database_limit' => $server->database_limit, 'allocation_limit' => $server->allocation_limit, 'backup_limit' => $server->backup_limit,
        ]);

        return ['limits' => ['memory_mb' => $server->memory, 'cpu_percent' => $server->cpu, 'disk_mb' => $server->disk], 'note' => 'A running server takes them over now or at its next restart.'];
    }

    private function options(array $params, User $user): array
    {
        if (isset($params['egg'])) {
            $egg = $this->egg($params['egg']);

            return [
                'egg' => ['id' => $egg->id, 'name' => $egg->name],
                'images' => array_keys($egg->docker_images),
                'variables' => $egg->variables()->orderBy('sort')->get()->map(fn ($v) => [
                    'name' => $v->env_variable,
                    'default' => Text::secretName($v->env_variable) ? Text::HIDDEN : $v->default_value,
                    'rules' => implode('|', (array) $v->rules),
                ] + ($v->description ? ['help' => mb_strimwidth($v->description, 0, 100, '…')] : []))->all(),
            ];
        }

        $search = mb_strtolower($params['search'] ?? '');
        $eggs = Egg::orderBy('name')->get()->filter(fn (Egg $e) => $search === '' || str_contains(mb_strtolower($e->name . ' ' . implode(' ', $e->tags ?? [])), $search));

        return [
            'eggs' => $eggs->take(30)->map(fn (Egg $e) => ['id' => $e->id, 'name' => $e->name])->values()->all(),
            'eggs_total' => $eggs->count(),
            'over_limit_allowed' => Settings::overLimit(),
            'nodes' => Node::orderBy('name')->get()->filter(fn (Node $n) => $user->canTarget($n))->take(20)->map(fn (Node $n) => [
                'id' => $n->id,
                'name' => $n->name,
                'free_memory_mb' => $this->free($n, 'memory'),
                'free_disk_mb' => $this->free($n, 'disk'),
                'free_ports' => $n->allocations()->whereNull('server_id')->orderBy('port')->limit(10)->pluck('port')->all(),
                'really_free_now' => $this->reallyFree($n),
            ])->values()->all(),
        ];
    }

    private function free(Node $node, string $resource): int|string
    {
        $total = $node->$resource;

        return $total ? (int) ($total * (1 + max(0, $node->{$resource . '_overallocate'}) / 100) - $node->servers()->sum($resource)) : 'unlimited';
    }

    /** @return array<string, int> what the machine has left, whatever the servers were promised */
    private function reallyFree(Node $node): array
    {
        $stats = $node->statistics();
        // Other disks of the node (a backup drive) do not hold servers.
        $disk = collect($stats['disk_details'] ?? [])->first(fn ($d) => in_array('Data', $d['tags'] ?? [], true));

        return array_filter([
            'memory_mb' => empty($stats['memory_total']) ? null : (int) (($stats['memory_total'] - $stats['memory_used']) / 1048576),
            'disk_mb' => $disk ? (int) (($disk['total_space'] - $disk['used_space']) / 1048576) : null,
        ], fn ($value) => $value !== null);
    }

    private function egg(string $wanted): Egg
    {
        if (ctype_digit($wanted) && $egg = Egg::find((int) $wanted)) {
            return $egg;
        }
        $found = Egg::all()->filter(fn (Egg $e) => str_contains(mb_strtolower($e->name), mb_strtolower($wanted)));
        $found = $found->filter(fn (Egg $e) => mb_strtolower($e->name) === mb_strtolower($wanted))->whenEmpty(fn () => $found);

        return match ($found->count()) {
            1 => $found->first(),
            0 => throw new Refused("No egg matches \"$wanted\". Use list_deploy_options.", 404),
            default => throw new Refused('Several eggs match: ' . $found->take(10)->map(fn (Egg $e) => "{$e->id} = {$e->name}")->join(', ')),
        };
    }

    private function previewCreate(array $params, User $user): array
    {
        $egg = $this->egg($params['egg']);
        [$memory, $disk, $cpu] = [(int) $params['memory_mb'], (int) $params['disk_mb'], (int) $params['cpu_percent']];

        $given = $params['variables'] ?? [];
        $known = $egg->variables()->pluck('default_value', 'env_variable');
        if ($unknown = array_diff(array_keys($given), $known->keys()->all())) {
            throw new Refused('This egg has no variable named ' . implode(', ', $unknown) . '. Its variables: ' . $known->keys()->join(', '));
        }
        $environment = array_merge($known->map(fn ($v) => (string) $v)->all(), array_map(fn ($v) => is_scalar($v) ? (string) $v : throw new Refused('Variables need simple values.'), $given));
        app(VariableValidatorService::class)->setUserLevel(User::USER_LEVEL_ADMIN)->handle($egg->id, $environment);

        $wanted = fn (Node $n) => $user->canTarget($n)
            && (!isset($params['node']) || (string) $n->id === $params['node'] || mb_strtolower($n->name) === mb_strtolower($params['node']));
        $nodes = app(FindViableNodesService::class)->handle($memory, $disk, $cpu)->filter($wanted);
        // Declared limits are bookkeeping: the administrator may let a human approve going past them.
        if ($nodes->isEmpty() && Settings::overLimit()) {
            $nodes = Node::where('public', true)->get()->filter($wanted);
        }
        $allocation = Allocation::whereIn('node_id', $nodes->pluck('id'))->whereNull('server_id')
            ->when(isset($params['port']), fn ($q) => $q->where('port', (int) $params['port']))
            ->orderBy('node_id')->orderBy('port')->first();
        if (!$allocation) {
            throw new Refused($nodes->isEmpty() ? 'No node has room for that (memory, disk, CPU). See list_deploy_options.' : 'No free allocation (port) on the nodes with room. An administrator has to add one.');
        }

        $image = $params['image'] ?? null;
        $images = $egg->docker_images;
        if ($image !== null) {
            $image = $images[$image] ?? (in_array($image, $images, true) ? $image : throw new Refused('This egg has these images: ' . implode(', ', array_keys($images))));
        }
        $data = [
            'name' => $params['name'], 'owner_id' => $user->id, 'egg_id' => $egg->id, 'allocation_id' => $allocation->id,
            'memory' => $memory, 'disk' => $disk, 'cpu' => $cpu, 'swap' => 0, 'io' => 500, 'oom_killer' => false,
            'environment' => $environment, 'database_limit' => 3, 'allocation_limit' => 0, 'backup_limit' => 2,
            'skip_scripts' => false, 'start_on_completion' => (bool) ($params['start'] ?? false),
        ] + ($image ? ['image' => $image] : []);

        $warning = $allocation->node->isViable($memory, $disk, $cpu) ? [] : [
            'warning' => 'This goes past the declared limits of the node.',
            'really_free_now' => $this->reallyFree($allocation->node),
        ];

        return ['params' => $data, 'preview' => $warning + [
            'create_server' => $params['name'], 'egg' => $egg->name, 'node' => $allocation->node->name,
            'address' => ($allocation->alias ?: $allocation->ip) . ':' . $allocation->port,
            'memory_mb' => $memory, 'cpu_percent' => $cpu, 'disk_mb' => $disk,
            'image' => $image ?? reset($images),
            'variables' => collect($environment)->map(fn ($v, $k) => Text::secretName($k) ? Text::HIDDEN : $v)->all(),
            'owner' => $user->username, 'start_after_install' => (bool) ($params['start'] ?? false),
            'access' => 'This application gets access to the new server.',
        ]];
    }

    private function create(array $data): array
    {
        Allocation::whereKey($data['allocation_id'])->whereNull('server_id')->exists() || throw new Refused('That port was taken meanwhile. Ask again.', 409);
        $server = app(ServerCreationService::class)->handle($data);

        return ['created' => $server->uuid_short, 'uuid' => $server->uuid, 'name' => $server->name, 'install' => 'installing', 'next' => 'Follow with get_server until install is "installed"; get_console with source "install" shows the log. Then check that it starts.'];
    }
}
