<?php

namespace Estcool9\McpBridge\Adapters;

use App\Models\Plugin;
use App\Models\Server;
use App\Models\User;
use Estcool9\McpBridge\Refused;

/**
 * One adapter per supported plugin. To add a plugin: extend this class and list it in config/mcp-bridge.php.
 * The MCP server builds its tools from actions(), so it needs no change.
 */
abstract class Adapter
{
    /** Adapter id, also the prefix of its actions. */
    public string $id;

    public string $pluginId;

    public string $version = '0.1.0';

    /** 'server' actions run on one server, 'account' actions on the caller's account. */
    public string $scope = 'server';

    /** Plugin versions from $min (included) to $below (excluded) were tested. */
    public string $min;

    public string $below;

    /**
     * @return array<string, array{description: string, write?: bool, permissions?: array<\App\Enums\SubuserPermission>, params?: array<string, array{0: string, 1: string}>}>
     *                                                                                                                                          params: name => [Laravel rules, description]
     */
    abstract public function actions(): array;

    /**
     * Check a write without side effects.
     *
     * @param  array<string, mixed>  $params
     * @return array{params: array<string, mixed>, preview: array<string, mixed>}
     */
    public function preview(string $action, array $params, User $user, ?Server $server): array
    {
        return ['params' => $params, 'preview' => $params];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    abstract public function run(string $action, array $params, User $user, ?Server $server): array;

    public function label(): string
    {
        return Plugin::find($this->pluginId)?->name ?? 'Pelican';
    }

    public function pluginVersion(): ?string
    {
        return Plugin::find($this->pluginId)?->version;
    }

    /** absent | disabled | incompatible | untested (reads only) | ready */
    public function status(): string
    {
        $plugin = Plugin::find($this->pluginId);

        return match (true) {
            !$plugin, $plugin->status->value === 'not_installed' => 'absent',
            $plugin->status->value === 'incompatible' => 'incompatible',
            $plugin->status->value !== 'enabled' => 'disabled',
            version_compare($plugin->version, $this->min, '<') => 'incompatible',
            version_compare($plugin->version, $this->below, '>=') => 'untested',
            default => 'ready',
        };
    }

    protected function refuse(string $message, int $status = 422): never
    {
        throw new Refused($message, $status);
    }
}
