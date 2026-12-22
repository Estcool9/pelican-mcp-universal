<?php

namespace Estcool9\McpBridge\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * What one user allowed one app to do: which servers, which actions.
 *
 * @property int $id
 * @property int $user_id
 * @property string[] $servers server UUIDs, or [ALL_SERVERS]
 * @property string[] $actions "adapter.action"
 */
class Grant extends Model
{
    /** Every server the user can access, including ones created later. */
    public const ALL_SERVERS = '*';

    public const ACCESS_TTL = 3600;

    public const REFRESH_DAYS = 30;

    protected $table = 'mcp_bridge_grants';

    protected $guarded = [];

    protected $casts = ['auto_approve' => 'boolean', 'accept_eula' => 'boolean', 'servers' => 'array', 'actions' => 'array', 'access_expires_at' => 'datetime', 'expires_at' => 'datetime', 'last_used_at' => 'datetime'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function allServers(): bool
    {
        return in_array(self::ALL_SERVERS, $this->servers, true);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} columns to store, token response to send */
    public static function newTokens(): array
    {
        $access = 'mcpb_at_' . Str::random(48);
        $refresh = 'mcpb_rt_' . Str::random(48);

        return [
            ['access_hash' => self::hash($access), 'access_expires_at' => now()->addSeconds(self::ACCESS_TTL), 'refresh_hash' => self::hash($refresh), 'expires_at' => now()->addDays(self::REFRESH_DAYS)],
            ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => self::ACCESS_TTL, 'refresh_token' => $refresh],
        ];
    }
}
