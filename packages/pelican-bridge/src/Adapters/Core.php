<?php

namespace Estcool9\McpBridge\Adapters;

use App\Enums\SubuserPermission as P;
use App\Models\Server;
use App\Models\User;
use App\Repositories\Daemon\DaemonServerRepository;
use App\Services\Backups\InitiateBackupService;

/** The Panel itself, for the MCP endpoint: state, power and backups. No console, no files. */
class Core extends Adapter
{
    public string $id = 'core';

    public string $pluginId = 'pelican';

    public function actions(): array
    {
        $power = fn (string $text, P $permission) => ['description' => $text, 'write' => true, 'permissions' => [$permission]];

        return [
            'status' => ['description' => 'State, resource usage and limits'],
            'backups' => ['description' => 'List backups', 'permissions' => [P::BackupRead]],
            'start' => $power('Start the server', P::ControlStart),
            'stop' => $power('Stop the server', P::ControlStop),
            'restart' => $power('Restart the server', P::ControlRestart),
            'kill' => $power('Force stop the server', P::ControlStop),
            'backup_create' => ['description' => 'Create a backup', 'write' => true, 'permissions' => [P::BackupCreate], 'params' => ['name' => ['nullable|string|max:100', 'Backup name']]],
        ];
    }

    public function status(): string
    {
        return 'ready';
    }

    public function pluginVersion(): ?string
    {
        return config('app.version');
    }

    public function run(string $action, array $params, User $user, ?Server $server): array
    {
        $daemon = fn () => app(DaemonServerRepository::class)->setServer($server);

        if ($action === 'status') {
            $details = $daemon()->getDetails();

            return [
                'state' => $details['state'] ?? 'unknown (the node did not answer)',
                'usage' => $details['utilization'] ?? null,
                'limits' => ['memory_mb' => $server->memory, 'disk_mb' => $server->disk, 'cpu_percent' => $server->cpu],
                'suspended' => $server->isSuspended(),
            ];
        }
        if ($action === 'backups') {
            return ['backups' => $server->backups()->latest()->limit(50)->get()->map(fn ($b) => ['uuid' => $b->uuid, 'name' => $b->name, 'bytes' => $b->bytes, 'successful' => $b->is_successful, 'created_at' => $b->created_at?->toIso8601String()])->all()];
        }
        if ($action === 'backup_create') {
            $backup = app(InitiateBackupService::class)->handle($server, $params['name'] ?? null);

            return ['backup_started' => $backup->uuid, 'name' => $backup->name];
        }

        $response = $daemon()->power($action);
        if (!$response->successful()) {
            $this->refuse('The node refused the power signal.', 502);
        }

        return ['sent' => $action];
    }
}
