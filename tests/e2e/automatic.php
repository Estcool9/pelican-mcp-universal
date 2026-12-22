<?php

// Automatic approval: off by default, only for the listed actions, only for the owner to turn on,
// and a file change can be undone from the history. Run by run.sh.

use App\Models\ActivityLog;
use App\Models\Database;
use App\Models\DatabaseHost;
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

    // Secrets: written by placeholder, never read back.
    $host = DatabaseHost::create(['name' => 'e2e', 'host' => '127.0.0.1', 'port' => 3306, 'username' => 'e2e', 'password' => 'fake-host-not-a-secret']);
    $database = (new Database())->forceFill(['server_id' => $server->id, 'database_host_id' => $host->id, 'database' => "s{$server->id}_shared", 'username' => 'u_e2e', 'password' => 'fake-db-not-a-secret', 'remote' => '%']);
    $database->save();
    $shared = Core::sharedSecret($server);
    $written = $run('file_write', ['path' => 'net.yml', 'content' => "note: {{db_password:s{$server->id}_shared}}\nsecret: '{{shared_secret}}'\n"]);
    $check(isset($written['result']), 'the placeholders were not written');
    $check($files->getContent('net.yml') === "note: fake-db-not-a-secret\nsecret: '$shared'\n", 'the Panel did not fill the placeholders');
    $seen = json_encode($gateway->run(app(Core::class), 'read', ['path' => 'net.yml'], $user, $server, null, $grant->id));
    $check(!str_contains($seen, 'fake-db-not-a-secret') && !str_contains($seen, $shared), 'a secret was read back');
    $run('file_write', ['path' => 'forwarding.secret', 'content' => 'fake-old-not-a-secret']);
    $diff = json_encode($run('file_write', ['path' => 'forwarding.secret', 'content' => '{{shared_secret}}']));
    $check(!str_contains($diff, 'fake-old') && !str_contains($diff, $shared), 'a .secret file showed its content');
    try {
        $run('file_write', ['path' => 'x.yml', 'content' => '{{db_password:s999_none}}']);
        $check(false, 'an unknown database was accepted');
    } catch (Estcool9\McpBridge\Refused) {
    }
    $database->delete();
    $host->delete();
    echo "automatic ok\n";
} finally {
    $client->delete();
    unlink(storage_path('app/mcp-bridge-settings.json'));
}
