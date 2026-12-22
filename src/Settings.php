<?php

namespace Estcool9\McpBridge;

use Illuminate\Support\Facades\File;

/**
 * What the administrator chose in the Panel. A JSON file in storage, so no .env edit and no
 * surprise with a cached config. Until something is saved here, MCP_BRIDGE_ACTIONS still applies.
 */
class Settings
{
    public static function enabled(): bool
    {
        return (bool) (self::all()['enabled'] ?? false);
    }

    /** @return string[] write actions agents may request */
    public static function actions(): array
    {
        return self::all()['actions']
            ?? array_values(array_filter(array_map('trim', explode(',', (string) config('mcp-bridge.actions')))));
    }

    /** @return string[] read actions the administrator turned off */
    public static function blocked(): array
    {
        return self::all()['blocked'] ?? [];
    }

    /** Whether agents may create servers on a node whose declared limits are already reached. */
    public static function overLimit(): bool
    {
        return (bool) (self::all()['over_limit'] ?? false);
    }

    /**
     * @param  string[]  $actions
     * @param  string[]  $blocked
     */
    public static function save(bool $enabled, array $actions, array $blocked = [], bool $overLimit = false): void
    {
        File::replace(self::file(), json_encode(['enabled' => $enabled, 'actions' => array_values($actions), 'blocked' => array_values($blocked), 'over_limit' => $overLimit], JSON_THROW_ON_ERROR));
    }

    /** @return array{enabled?: bool, actions?: string[], blocked?: string[]} */
    private static function all(): array
    {
        return File::exists(self::file()) ? (json_decode(File::get(self::file()), true) ?: []) : [];
    }

    private static function file(): string
    {
        return storage_path('app/mcp-bridge-settings.json');
    }
}
