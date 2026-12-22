<?php

namespace Estcool9\McpBridge\Adapters;

use App\Enums\SubuserPermission as P;
use App\Models\Server;
use App\Models\User;

/**
 * Egg Selector is proprietary and publishes no interface for its allowed-egg rules, so changing an egg
 * is deliberately not offered: calling the Panel's EggChangerService would skip those rules.
 */
class EggSelector extends Adapter
{
    public string $id = 'egg_selector';

    public string $pluginId = 'egg-selector';

    public string $min = '1.0.3';

    public string $below = '1.1.0';

    public function actions(): array
    {
        return ['info' => ['description' => 'Current egg of the server and what Egg Selector support is available', 'permissions' => [P::StartupRead]]];
    }

    public function run(string $action, array $params, User $user, ?Server $server): array
    {
        $egg = $server->egg;

        return [
            'egg' => ['name' => $egg->name, 'tags' => $egg->tags ?? [], 'features' => $egg->features ?? []],
            'change_supported' => false,
            'reason' => 'Egg Selector exposes no interface for its rules. Change the egg on the server Startup page.',
        ];
    }
}
