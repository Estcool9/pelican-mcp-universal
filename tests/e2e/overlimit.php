<?php

// A node whose declared limits are reached: creation is refused unless the administrator allows it,
// and then the approval preview says so and the server is really created. Run by run.sh.

use App\Models\Egg;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use Estcool9\McpBridge\Adapters\Provisioning;
use Estcool9\McpBridge\Refused;
use Estcool9\McpBridge\Settings;

$node = Node::first();
$was = $node->only(['memory', 'memory_overallocate']);
$node->forceFill(['memory' => 1, 'memory_overallocate' => 0])->saveQuietly();
$user = User::where('username', 'boss')->firstOrFail();
$params = ['name' => 'over-limit', 'egg' => (string) Egg::where('name', 'Paper')->value('id'), 'memory_mb' => 2048, 'disk_mb' => 1024, 'cpu_percent' => 100];
$provisioning = app(Provisioning::class);

try {
    Settings::save(true, []);
    try {
        $provisioning->preview('create', $params, $user, null);
        throw new RuntimeException('going past the limit was not refused');
    } catch (Refused) {
    }

    Settings::save(true, [], [], true);
    $asked = $provisioning->preview('create', $params, $user, null);
    isset($asked['preview']['warning']) || throw new RuntimeException('the approval does not warn');
    $provisioning->run('create', $asked['params'], $user, null);
    Server::where('name', 'over-limit')->exists() || throw new RuntimeException('the server was not created');
    echo "overlimit ok\n";
} finally {
    Server::where('name', 'over-limit')->delete();
    $node->forceFill($was)->saveQuietly();
    unlink(storage_path('app/mcp-bridge-settings.json'));
}
