<?php

namespace Estcool9\McpBridge\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $client_id
 * @property string $name
 * @property string[] $redirect_uris
 */
class Client extends Model
{
    protected $table = 'mcp_bridge_clients';

    protected $fillable = ['client_id', 'name', 'redirect_uris'];

    protected $casts = ['redirect_uris' => 'array'];

    public function grants(): HasMany
    {
        return $this->hasMany(Grant::class, 'client_id');
    }
}
