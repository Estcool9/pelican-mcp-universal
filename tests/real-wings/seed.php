<?php
// TEST PANEL ONLY: an egg whose install and "game" are local shell scripts, so nothing is downloaded.
[$_, $panel] = $argv;
require "$panel/vendor/autoload.php";
$app = require "$panel/bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\{Allocation, Egg, EggVariable, Node};
use Illuminate\Support\Str;

$install = <<<'SH'
#!/bin/bash
cd /mnt/server
echo "Installing test game $GAME_VERSION"
if [ "$GAME_VERSION" = "broken" ]; then echo "ERROR: Failed to download version broken: not found"; exit 1; fi
cat > server.sh <<'GAME'
echo "[INFO] Starting test game $GAME_VERSION"
if ! grep -q '^eula=true' eula.txt; then echo "[ERROR] You need to agree to the EULA in order to run the server."; exit 1; fi
echo "[INFO] rcon.password=$RCON_PASSWORD"
echo "Done! For help, type help"
while read -r line; do
  case "$line" in
    stop) echo "[INFO] Stopping"; exit 0 ;;
    "say "*) echo "[CHAT] ${line#say }" ;;
    *) echo "Unknown command: $line" ;;
  esac
done
GAME
printf 'eula=false\n' > eula.txt
printf '#Minecraft server properties\nwhite-list=false\nview-distance=12\nserver-port=%s\nrcon.password=%s\nmotd=Test\n' "$SERVER_PORT" "$RCON_PASSWORD" > server.properties
mkdir -p plugins/Demo && printf 'enabled: true\n' > plugins/Demo/config.yml
echo "Installation done"
SH;

$egg = Egg::firstWhere('name', 'Test Game') ?? Egg::forceCreate(['uuid' => (string) Str::uuid(), 'name' => 'Test Game', 'author' => 'test@example.test', 'tags' => ['minecraft', 'test'], 'features' => [], 'docker_images' => ['Java 25' => 'ghcr.io/pelican-eggs/yolks:java_25'], 'startup_commands' => ['default' => 'sh server.sh'], 'config_files' => '{}', 'config_startup' => '{"done": "Done!"}', 'config_logs' => '{}', 'config_stop' => 'stop', 'script_install' => $install, 'script_container' => 'eclipse-temurin:21-jre', 'script_entry' => 'bash', 'script_is_privileged' => false, 'update_url' => null]);
foreach ([['GAME_VERSION', '1.0', ['required', 'string', 'max:20']], ['RCON_PASSWORD', 'hunter2-rcon-pw', ['required', 'string', 'max:40']]] as $i => [$env, $default, $rules]) {
    EggVariable::firstWhere(['egg_id' => $egg->id, 'env_variable' => $env]) ?? EggVariable::forceCreate(['egg_id' => $egg->id, 'name' => $env, 'description' => '', 'env_variable' => $env, 'default_value' => $default, 'user_viewable' => true, 'user_editable' => true, 'rules' => $rules, 'sort' => $i]);
}
$node = Node::first();
foreach (range(25600, 25605) as $port) {
    Allocation::firstOrCreate(['node_id' => $node->id, 'ip' => Allocation::first()->ip, 'port' => $port]);
}
echo "egg {$egg->id} on {$node->name}\n";
