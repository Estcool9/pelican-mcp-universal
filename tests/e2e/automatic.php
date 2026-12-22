<?php

// Automatic approval: off by default, only for the listed actions, only for the owner to turn on,
// and a file change can be undone from the history. Run by run.sh.

use App\Models\ActivityLog;
use App\Models\Server;
use App\Models\User;
use App\Repositories\Daemon\DaemonFileRepository;
use Estcool9\McpBridge\Adapters\Core;
use Estcool9\McpBridge\Filament\Pages\AiAgents;
use Estcool9\McpBridge\Gateway;
use Estcool9\McpBridge\Models\Client;
use Estcool9\McpBridge\Models\Grant;
use Estcool9\McpBridge\Settings;
use Illuminate\Support\Str;

$check = fn (bool $ok, string $what) => $ok || throw new RuntimeException($what);
$server = Server::where('name', 'alpha')->firstOrFail();
$user = User::where('username', 'owner')->firstOrFail();
$client = Client::create(['client_id' => Str::random(40), 'name' => 'auto test', 'redirect_uris' => ['http://127.0.0.1:9999/cb']]);
$grant = Grant::create(['client_id' => $client->id, 'user_id' => $user->id, 'servers' => [$server->uuid], 'actions' => []] + Grant::newTokens()[0]);
$files = app(DaemonFileRepository::class)->setServer($server);
$gateway = app(Gateway::class);
$run = fn (string $action, array $params) => $gateway->run(app(Core::class), $action, $params, $user, $server, null, $grant->id, 'auto test');

try {
    Settings::save(true, ['core.file_write', 'core.file_delete']);
    $files->putContent('auto.txt', "before\n")->throw();
    auth()->login($user);

    $check(isset($run('file_write', ['path' => 'auto.txt', 'content' => "after\n"])['pending']), 'it must ask by default');

    auth()->login(User::where('username', 'boss')->firstOrFail());
    try {
        (new AiAgents())->toggleAuto($grant->id);
    } catch (Illuminate\Database\Eloquent\ModelNotFoundException) {
    }
    $check(!$grant->refresh()->auto_approve, 'another administrator turned it on');

    auth()->login($user);
    (new AiAgents())->toggleAuto($grant->id);
    $check($grant->refresh()->auto_approve, 'the owner could not turn it on');

    $check(isset($run('file_write', ['path' => 'auto.txt', 'content' => "after\n"])['result']), 'the listed action still asked');
    $check($files->getContent('auto.txt') === "after\n", 'the file did not change');
    $check(isset($run('file_delete', ['path' => 'auto.txt'])['pending']), 'deleting must always ask');

    $log = ActivityLog::where('event', 'mcp-bridge:core-file_write')->latest('id')->firstOrFail();
    $check($log->properties['approval'] === 'automatic', 'the history does not say it was automatic');
    $page = Livewire\Livewire::mount(AiAgents::class);
    $check(str_contains($page, 'Automatic approval: ON') && str_contains($page, 'wire:click="undo(' . $log->id . ')"'), 'the page does not show the switch and Undo');
    (new AiAgents())->undo($log->id);
    $check($files->getContent('auto.txt') === "before\n", 'undo did not restore the file');
    echo "automatic ok\n";
} finally {
    $client->delete();
    unlink(storage_path('app/mcp-bridge-settings.json'));
}
