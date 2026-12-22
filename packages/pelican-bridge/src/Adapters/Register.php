<?php

namespace Estcool9\McpBridge\Adapters;

use App\Models\Server;
use App\Models\User;
use Filament\Facades\Filament;

class Register extends Adapter
{
    public string $id = 'register';

    public string $pluginId = 'register';

    public string $scope = 'account';

    public string $min = '1.0.0';

    public string $below = '1.1.0';

    public function actions(): array
    {
        return ['status' => ['description' => 'Whether self registration is open on this Panel']];
    }

    public function run(string $action, array $params, User $user, ?Server $server): array
    {
        return [
            'registration_open' => Filament::getPanel('app')->hasRegistration(),
            'configurable_options' => [],
            'note' => 'The plugin has no settings. Accounts are never created through this bridge.',
        ];
    }
}
