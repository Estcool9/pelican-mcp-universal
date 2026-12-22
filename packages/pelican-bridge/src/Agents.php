<?php

namespace Estcool9\McpBridge;

use Illuminate\Support\Facades\File;

/**
 * Paired MCP servers. The Panel only ever stores the SHA-256 of an agent's credential,
 * and that credential is accepted by the bridge routes alone, never by the Panel API.
 */
class Agents
{
    /** @return array<string, array{hash: string, user_id: int, created_at: string}> */
    public static function all(): array
    {
        $file = self::file();

        return File::exists($file) ? (json_decode(File::get($file), true) ?: []) : [];
    }

    public static function pair(string $name, string $hash, int $userId): void
    {
        self::save([...self::all(), $name => ['hash' => $hash, 'user_id' => $userId, 'created_at' => now()->toIso8601String()]]);
    }

    public static function unpair(string $name): bool
    {
        $agents = self::all();
        $found = isset($agents[$name]);
        unset($agents[$name]);
        self::save($agents);

        return $found;
    }

    public static function userIdFor(string $credential): ?int
    {
        $hash = hash('sha256', $credential);
        foreach (self::all() as $agent) {
            if (hash_equals($agent['hash'], $hash)) {
                return $agent['user_id'];
            }
        }

        return null;
    }

    private static function save(array $agents): void
    {
        File::replace(self::file(), json_encode($agents, JSON_THROW_ON_ERROR));
    }

    private static function file(): string
    {
        return storage_path('app/mcp-bridge-agents.json');
    }
}
