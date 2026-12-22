<?php

// TEST PANEL ONLY. Run with: php seed.php <panel dir> <output json>
[$_, $panel, $out] = $argv;
require "$panel/vendor/autoload.php";
$app = require "$panel/bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\{Allocation, Egg, EggVariable, Node, Server, Subuser, User};
use App\Services\Servers\ServerCreationService;
use App\Services\Users\UserCreationService;

$users = app(UserCreationService::class);
$mk = fn (string $name, bool $admin = false) => $users->handle(['username' => $name, 'email' => "$name@example.test", 'password' => 'Test-only-password-1', 'root_admin' => $admin]);
$admin = $mk('boss', true);
$owner = $mk('owner');
$guest = $mk('guest');

$egg = function (string $name, array $tags, array $features): Egg {
    $egg = Egg::forceCreate(['uuid' => (string) Str::uuid(), 'name' => $name, 'author' => 'test@example.test', 'tags' => $tags, 'features' => $features, 'docker_images' => ['java' => 'ghcr.io/example/java:21'], 'startup_commands' => ['default' => 'java -jar server.jar'], 'config_files' => '{}', 'config_startup' => '{}', 'config_logs' => '{}', 'config_stop' => 'stop', 'script_install' => '', 'script_container' => 'alpine', 'script_entry' => 'ash', 'script_is_privileged' => false, 'update_url' => null]);
    foreach ([['MINECRAFT_VERSION', '1.21.1', true], ['SERVER_SECRET', 'hunter2-secret', false], ['RCON_PASSWORD', 'rcon-s3cret', true]] as $i => [$env, $default, $editable]) {
        EggVariable::forceCreate(['egg_id' => $egg->id, 'name' => $env, 'description' => '', 'env_variable' => $env, 'default_value' => $default, 'user_viewable' => true, 'user_editable' => $editable, 'rules' => ['required', 'string', 'max:40'], 'sort' => $i]);
    }

    return $egg;
};
$paper = $egg('Paper', ['minecraft', 'paper'], ['modrinth_plugins']);
$other = $egg('Vanilla', ['minecraft'], []);

$node = Node::forceCreate(['uuid' => (string) Str::uuid(), 'public' => true, 'name' => 'node-1', 'fqdn' => '127.0.0.1', 'scheme' => 'http', 'behind_proxy' => false, 'memory' => 0, 'memory_overallocate' => 0, 'disk' => 0, 'disk_overallocate' => 0, 'cpu' => 0, 'cpu_overallocate' => 0, 'upload_size' => 100, 'daemon_token_id' => Str::random(16), 'daemon_token' => Str::random(64), 'daemon_listen' => 8390, 'daemon_connect' => 8390, 'daemon_sftp' => 2022, 'daemon_base' => '/var/lib/pelican/volumes', 'tags' => ['user_creatable_servers']]);
if (Illuminate\Support\Facades\Schema::hasColumn('nodes', 'subdomain_target')) {
    $node->forceFill(['subdomain_target' => 'node.example.test'])->save();
}
$allocations = collect(range(25565, 25570))->map(fn ($port) => Allocation::forceCreate(['node_id' => $node->id, 'ip' => '203.0.113.10', 'port' => $port]));

$server = function (string $name, User $user, int $i) use ($paper, $allocations): Server {
    return app(ServerCreationService::class)->handle(['name' => $name, 'owner_id' => $user->id, 'egg_id' => $paper->id, 'allocation_id' => $allocations[$i]->id, 'cpu' => 100, 'memory' => 1024, 'disk' => 2048, 'swap' => 0, 'io' => 500, 'environment' => ['MINECRAFT_VERSION' => '1.21.1', 'SERVER_SECRET' => 'hunter2-secret', 'RCON_PASSWORD' => 'rcon-s3cret'], 'database_limit' => 0, 'allocation_limit' => 0, 'backup_limit' => 2, 'skip_scripts' => true, 'start_on_completion' => false, 'oom_killer' => false]);
};
$a = $server('alpha', $owner, 0);
$b = $server('bravo', $admin, 1);
Server::query()->update(['status' => null, 'installed_at' => now()]);
Subuser::forceCreate(['user_id' => $guest->id, 'server_id' => $a->id, 'permissions' => ['websocket.connect', 'file.read', 'file.read-content']]);

if (class_exists(Boy132\Subdomains\Models\CloudflareDomain::class)) {
    Boy132\Subdomains\Models\CloudflareDomain::create(['name' => 'example.test', 'allowed_record_types' => []]);
    $a->forceFill(['subdomain_limit' => 1])->save();
}
if (class_exists(Boy132\UserCreatableServers\Models\UserResourceLimits::class)) {
    Boy132\UserCreatableServers\Models\UserResourceLimits::create(['user_id' => $owner->id, 'cpu' => 200, 'memory' => 4096, 'disk' => 8192, 'server_limit' => 2]);
}

$key = function (User $user) {
    $token = $user->createToken('e2e', []);

    return $token->accessToken->identifier . $token->plainTextToken;
};
file_put_contents($out, json_encode(['owner' => $key($owner), 'guest' => $key($guest), 'admin' => $key($admin), 'alpha' => $a->uuid, 'bravo' => $b->uuid, 'paperEgg' => $paper->id, 'vanillaEgg' => $other->id]));
