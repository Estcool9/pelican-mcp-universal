<?php

namespace Estcool9\McpBridge\Adapters;

use App\Enums\SubuserPermission as P;
use App\Models\Server;
use App\Models\User;
use App\Repositories\Daemon\DaemonFileRepository;
use App\Repositories\Daemon\DaemonServerRepository;
use Estcool9\McpBridge\Refused;
use Throwable;

/** State, console and diagnosis of one server, short by default. */
class Diagnosis
{
    private const ERROR = '/\b(error|exception|fatal|severe|warn(ing)?|failed|failure|caused by|denied|crash(ed)?|killed|unable|could not|cannot)\b/i';

    /** @var array<string, array{0: string, 1: string}> pattern => [problem, what to do] */
    private const SIGNATURES = [
        '/agree to the EULA/i' => ['The Minecraft EULA is not accepted.', 'If the user accepts https://aka.ms/MinecraftEULA, set eula=true in /eula.txt, then start.'],
        '/FAILED TO BIND|Address already in use|BindException/i' => ['The server cannot open its network port.', 'Make the port in the game configuration (server.properties: server-port) match the server allocation.'],
        '/OutOfMemoryError|exit code:? 137|Out of memory|oom[- ]?kill/i' => ['The server runs out of memory.', 'Raise the memory limit, or lower what the game uses (view distance, plugins, heap flags).'],
        '/UnsupportedClassVersionError|compiled by a more recent version|requires (running )?(at least )?Java \d+/i' => ['The Java version of the image is too old for this software.', 'Switch the server to a newer Java image in its startup settings.'],
        '/Unable to access jarfile|Could not find or load main class|Invalid or corrupt jarfile/i' => ['The server file to launch is missing or broken.', 'Check SERVER_JARFILE and the version variable, then reinstall.'],
        '/UnknownDependencyException|Unknown(\/missing)? dependency|requires .* to be installed|Missing or unsupported mandatory dependencies/i' => ['A plugin or mod is missing a dependency.', 'Install the dependency named in the line, or remove the plugin that needs it.'],
        '/InvalidPluginException|InvalidDescriptionException|Unsupported API version|Could not load \'?plugins/i' => ['A plugin cannot be loaded by this server version.', 'Update the plugin to a build for this version, or remove it.'],
        '/No space left on device|disk quota|not enough disk space/i' => ['The disk is full.', 'Delete old files or raise the disk limit.'],
        '/YAMLException|while parsing|ScannerException|ParserException|JsonSyntaxException|MalformedJsonException|Failed to load properties/i' => ['A configuration file has a syntax error.', 'Read the file named nearby and fix the syntax.'],
        '/Invalid server version|version .* (not found|does not exist)|Failed to download|HTTP (404|error)/i' => ['A download or the requested version failed.', 'Check the version variable of the egg, then reinstall.'],
    ];

    public function summary(User $user, Server $server): array
    {
        $details = $this->details($server);
        $admin = $user->can('update', $server);
        $usage = $details['utilization'] ?? null;

        return [
            'id' => $server->uuid_short,
            'name' => $server->name,
            'state' => $details === null ? 'unknown: the node (Wings) did not answer' : ($details['state'] ?? 'unknown'),
            'install' => $server->status?->value ?? ($server->installed_at ? 'installed' : 'not installed'),
            'suspended' => $server->isSuspended(),
            'usage' => $usage ? ['memory_mb' => (int) round($usage['memory_bytes'] / 1048576), 'cpu_percent' => round($usage['cpu_absolute'], 1), 'disk_mb' => (int) round($usage['disk_bytes'] / 1048576), 'uptime_s' => (int) (($usage['uptime'] ?? 0) / 1000)] : null,
            'limits' => ['memory_mb' => $server->memory, 'cpu_percent' => $server->cpu, 'disk_mb' => $server->disk],
            'node' => $server->node->name,
            'addresses' => $server->allocations->sortByDesc(fn ($a) => $a->id === $server->allocation_id)->map(fn ($a) => "{$a->alias}:{$a->port}" === ':' . $a->port ? "{$a->ip}:{$a->port}" : "{$a->alias}:{$a->port}")->values()->all(),
            'egg' => $server->egg->name,
            'image' => $server->image,
            'variables' => $server->variables()->get()->filter(fn ($v) => $admin || $v->user_viewable)->mapWithKeys(fn ($v) => [$v->env_variable => \Estcool9\McpBridge\Text::secretName($v->env_variable) ? \Estcool9\McpBridge\Text::HIDDEN : (string) ($v->server_value ?? $v->default_value)])->all(),
            'description' => $server->description ?: null,
        ];
    }

    public function console(Server $server, int $lines, bool $errorsOnly, string $source): array
    {
        $all = $source === 'install' ? $this->installLog($server) : $this->logs($server, $errorsOnly ? 500 : $lines);
        if ($errorsOnly) {
            $all = array_values(preg_grep(self::ERROR, $all));
        }
        $shown = array_slice($all, -$lines);

        return ['source' => $source, 'lines' => $shown] + ($shown ? [] : ['note' => $errorsOnly ? 'No error line found.' : 'No output.']);
    }

    /** @return string[] */
    public function tail(Server $server, int $lines): array
    {
        try {
            return $this->logs($server, $lines);
        } catch (Throwable) {
            return [];
        }
    }

    public function command(Server $server, string $command): array
    {
        if (($this->details($server)['state'] ?? null) !== 'running' && ($this->details($server)['state'] ?? null) !== 'starting') {
            throw new Refused('The server must be running to receive commands.', 409);
        }
        $before = $this->logs($server, 100);
        if (!app(DaemonServerRepository::class)->setServer($server)->getHttpClient()->post("/api/servers/{$server->uuid}/commands", ['commands' => [$command]])->successful()) {
            throw new Refused('The node refused the command.', 502);
        }
        sleep(2);
        $after = $this->logs($server, 100);

        // The log window moved: what is new starts after the longest end of "before" found at the start of "after".
        $new = $after;
        for ($skip = 0; $skip < count($before); $skip++) {
            $kept = array_slice($before, $skip);
            if (array_slice($after, 0, count($kept)) === $kept) {
                $new = array_slice($after, count($kept));
                break;
            }
        }

        return ['sent' => $command, 'output' => array_slice($new, -40)] + ($new ? [] : ['note' => 'Nothing printed within 2 seconds. get_console shows later output.']);
    }

    public function diagnose(User $user, Server $server): array
    {
        $summary = $this->summary($user, $server);
        $findings = [];
        $add = function (string $problem, array $evidence, string $suggestion) use (&$findings) {
            $findings[] = ['problem' => $problem, 'evidence' => $evidence, 'suggestion' => $suggestion];
        };

        $silent = str_starts_with($summary['state'], 'unknown');
        if ($silent) {
            $add('The node (Wings) does not answer.', [$summary['state']], 'An administrator has to check the Wings service of node ' . $summary['node'] . '.');
        }
        if ($summary['suspended']) {
            $add('The server is suspended.', ['suspended: true'], 'Ask an administrator to unsuspend it.');
        }
        $installFailed = str_ends_with($summary['install'], 'failed');
        if ($installFailed) {
            $add('The installation failed.', $silent ? [] : array_slice(array_values(preg_grep(self::ERROR, $this->safe(fn () => $this->installLog($server)))), -5), 'Read get_console with source "install", fix the cause (often a version variable), then reinstall.');
        } elseif ($summary['install'] === 'installing') {
            $add('The installation is still running.', ['install: installing'], 'Wait, then check again.');
        }

        // A silent node is not asked again: each call would wait for its timeout.
        $console = $silent ? [] : $this->safe(fn () => $this->logs($server, 500));
        $haystack = $installFailed && !$silent ? [...$console, ...$this->safe(fn () => $this->installLog($server))] : $console;
        foreach (self::SIGNATURES as $pattern => [$problem, $suggestion]) {
            if ($matches = preg_grep($pattern, $haystack)) {
                $add($problem, array_slice(array_values(array_unique($matches)), -3), $suggestion);
            }
        }

        foreach (['memory_mb', 'disk_mb'] as $resource) {
            $limit = $summary['limits'][$resource];
            if ($limit && ($summary['usage'][$resource] ?? 0) >= $limit * 0.95) {
                $add('Usage is at the ' . str_replace('_mb', '', $resource) . ' limit.', ["$resource: {$summary['usage'][$resource]} of $limit"], 'Free space or raise the limit.');
            }
        }

        // Only what the user could read anyway.
        if (!$silent && in_array('minecraft', $server->egg->tags ?? [], true) && $user->can(P::FileReadContent, $server)) {
            $properties = $this->safe(fn () => explode("\n", app(DaemonFileRepository::class)->setServer($server)->getContent('server.properties', 65536)));
            foreach (preg_grep('/^server-port=/', $properties) as $line) {
                $port = (int) substr($line, 12);
                if ($server->allocation && $port !== $server->allocation->port) {
                    $add('server.properties uses another port than the server allocation.', [trim($line), "allocation port: {$server->allocation->port}"], "Set server-port={$server->allocation->port}.");
                }
            }
        }

        // Different lines only: repeated ones say nothing new.
        $errors = array_values(preg_grep(self::ERROR, $console));
        $errors = array_values(array_reverse(array_unique(array_reverse($errors))));

        return [
            'server' => ['id' => $summary['id'], 'name' => $summary['name'], 'state' => $summary['state'], 'install' => $summary['install'], 'egg' => $summary['egg'], 'usage' => $summary['usage'], 'limits' => $summary['limits']],
            'findings' => $findings,
            'recent_errors' => array_slice($errors, -12),
            'note' => $findings ? 'Findings are pattern matches: confirm them against the evidence, and check the state again after any fix.' : 'No known cause matched. Look at recent_errors, get_console and the configuration files.',
        ];
    }

    private function details(Server $server): ?array
    {
        try {
            return app(DaemonServerRepository::class)->setServer($server)->getDetailsIfAnswered(3);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return string[] */
    private function logs(Server $server, int $size): array
    {
        $response = app(DaemonServerRepository::class)->setServer($server)->getHttpClient()->get("/api/servers/{$server->uuid}/logs", ['size' => min(500, max(1, $size))]);
        if (!$response->successful()) {
            throw new Refused('The node (Wings) did not return the console.', 502);
        }

        return $this->clean($server, implode("\n", (array) $response->json('data')), $size);
    }

    /** @return string[] */
    private function installLog(Server $server): array
    {
        try {
            $log = app(DaemonServerRepository::class)->setServer($server)->getInstallLogs();
        } catch (Throwable) {
            throw new Refused('No install log is available on the node.', 404);
        }

        return $this->clean($server, $log, 500);
    }

    /** @return string[] without terminal colours, secrets or very long lines */
    private function clean(Server $server, string $text, int $keep): array
    {
        $text = preg_replace('/\x1b\[[0-9;?]*[A-Za-z]|[\x00-\x08\x0b-\x1f]/', '', mb_scrub($text)) ?? '';
        $lines = array_values(array_filter(explode("\n", Core::mask($server, $text)), fn ($l) => trim($l) !== ''));

        return array_map(fn ($l) => mb_strimwidth($l, 0, 300, '…'), array_slice($lines, -$keep));
    }

    /** @return string[] */
    private function safe(callable $read): array
    {
        try {
            return $read();
        } catch (Throwable) {
            return [];
        }
    }
}
