<?php

namespace Estcool9\McpBridge;

use Estcool9\McpBridge\Models\Grant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Short lived approval requests, kept in the Panel cache (no migration). */
class Approvals
{
    private const MAX_PENDING = 20;

    /**
     * @param  array<string, mixed>  $params  what the caller asked for; execution is bound to it
     * @param  array<string, mixed>  $resolved  what will really run
     * @param  array<string, mixed>  $preview
     * @return array<string, mixed>
     */
    public function create(int $userId, ?string $server, string $action, array $params, array $resolved, array $preview, ?int $agent = null, ?string $agentName = null): array
    {
        if (count($this->forUser($userId)) >= self::MAX_PENDING) {
            throw new Refused('Too many pending approvals. Approve or deny some first.', 429);
        }

        $approval = [
            'id' => (string) Str::uuid(),
            'user_id' => $userId,
            'server' => $server,
            'action' => $action,
            'agent' => $agent,
            'agent_name' => $agentName,
            'hash' => $this->hash($action, $server, $params),
            'params' => $resolved,
            'preview' => $preview,
            'status' => 'pending',
            'expires_at' => now()->addMinutes(max(1, (int) config('mcp-bridge.approval_ttl')))->toIso8601String(),
        ];

        $this->put($approval);
        // Not the index key itself: on Redis a lock and a value of the same name are one entry.
        Cache::lock("mcp-bridge:index-lock:$userId", 5)->block(3, fn () => Cache::put(
            "mcp-bridge:index:$userId",
            [...array_keys($this->forUser($userId)), $approval['id']],
            now()->addDay()
        ));

        return $approval;
    }

    /** @return array<string, mixed> */
    public function find(string $id, int $userId): array
    {
        $approval = Cache::get("mcp-bridge:approval:$id");

        // Someone else's approval looks exactly like a missing one.
        if (!is_array($approval) || $approval['user_id'] !== $userId) {
            throw new Refused('Approval not found or expired.', 404);
        }

        return $approval;
    }

    /** @return array<string, array<string, mixed>> */
    public function forUser(int $userId): array
    {
        $found = [];
        foreach (Cache::get("mcp-bridge:index:$userId", []) as $id) {
            $approval = Cache::get("mcp-bridge:approval:$id");
            // A revoked application's requests disappear with it.
            if (is_array($approval) && (($approval['agent'] ?? null) === null || Grant::whereKey($approval['agent'])->exists())) {
                $found[$id] = $approval;
            }
        }

        return $found;
    }

    public function decide(string $id, int $userId, bool $approve): void
    {
        Cache::lock("mcp-bridge:lock:$id", 10)->block(3, function () use ($id, $userId, $approve) {
            $approval = $this->find($id, $userId);
            if ($approval['status'] === 'pending') {
                $approval['status'] = $approve ? 'approved' : 'denied';
                $this->put($approval);
            }
        });
    }

    /**
     * Single use: an approved request is removed as it is handed out.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function consume(string $id, int $userId, ?string $server, string $action, array $params, ?int $agent = null): array
    {
        return Cache::lock("mcp-bridge:lock:$id", 10)->block(3, function () use ($id, $userId, $server, $action, $params, $agent) {
            $approval = $this->find($id, $userId);

            if (($approval['agent'] ?? null) !== $agent || !hash_equals($approval['hash'], $this->hash($action, $server, $params))) {
                throw new Refused('This approval was granted for a different operation.', 409);
            }
            if ($approval['status'] !== 'approved') {
                throw new Refused("Approval is {$approval['status']}. A human must approve it in the Panel first.", 409);
            }

            Cache::forget("mcp-bridge:approval:$id");

            return $approval;
        });
    }

    /** @param  array<string, mixed>  $approval */
    private function put(array $approval): void
    {
        Cache::put("mcp-bridge:approval:{$approval['id']}", $approval, \Carbon\Carbon::parse($approval['expires_at']));
    }

    /** @param  array<string, mixed>  $params */
    private function hash(string $action, ?string $server, array $params): string
    {
        $sort = function (mixed $value) use (&$sort): mixed {
            if (!is_array($value)) {
                // "5" and 5 are the same request.
                return is_scalar($value) ? (string) $value : $value;
            }
            ksort($value);

            return array_map($sort, $value);
        };

        return hash('sha256', json_encode([$action, $server, $sort($params)], JSON_THROW_ON_ERROR));
    }
}
