<?php

// The Minecraft EULA: only the owner of a connection can accept it, and only then is the agent told. Run by run.sh.

use App\Models\User;
use Estcool9\McpBridge\Filament\Pages\AiAgents;
use Estcool9\McpBridge\Mcp\Tools;
use Estcool9\McpBridge\Models\Client;
use Estcool9\McpBridge\Models\Grant;
use Illuminate\Support\Str;

$check = fn (bool $ok, string $what) => $ok || throw new RuntimeException($what);
$user = User::where('username', 'owner')->firstOrFail();
$client = Client::create(['client_id' => Str::random(40), 'name' => 'eula test', 'redirect_uris' => ['http://127.0.0.1:9999/cb']]);
$grant = Grant::create(['client_id' => $client->id, 'user_id' => $user->id, 'servers' => [], 'actions' => []] + Grant::newTokens()[0]);
$told = fn () => str_contains(json_encode(app(Tools::class)->call($grant->refresh(), $user, 'discover_capabilities', [])), 'eula=true');

try {
    auth()->login($user);
    $check(!$told(), 'told before the user accepted');
    auth()->login(User::where('username', 'boss')->firstOrFail());
    try {
        (new AiAgents())->toggleEula($grant->id);
    } catch (Illuminate\Database\Eloquent\ModelNotFoundException) {
    }
    $check(!$told(), 'someone else accepted for the user');
    auth()->login($user);
    (new AiAgents())->toggleEula($grant->id);
    $check($told(), 'the agent was not told');
    $check(str_contains(Livewire\Livewire::mount(AiAgents::class), 'Minecraft EULA: accepted'), 'the page does not show it');
    echo "eula ok\n";
} finally {
    $client->delete();
}
