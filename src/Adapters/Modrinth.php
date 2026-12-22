<?php

namespace Estcool9\McpBridge\Adapters;

use App\Enums\SubuserPermission as P;
use App\Models\Server;
use App\Models\User;
use Boy132\MinecraftModrinth\Enums\ModrinthProjectType;
use Boy132\MinecraftModrinth\Services\MinecraftModrinthService;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class Modrinth extends Adapter
{
    public string $id = 'modrinth';

    public string $pluginId = 'minecraft-modrinth';

    public string $min = '1.1.2';

    public string $below = '1.2.0';

    public function actions(): array
    {
        $type = ['nullable|in:mod,plugin', 'mod or plugin; default: what the server supports'];
        $project = ['required|string|regex:/^[A-Za-z0-9_-]{1,64}$/', 'Modrinth project id or slug'];
        $version = ['nullable|string|regex:/^[A-Za-z0-9]{1,64}$/', 'Version id; default: newest compatible release'];
        $read = [P::FileRead, P::FileReadContent];

        return [
            'search' => ['description' => 'Search projects compatible with this server', 'permissions' => $read, 'params' => ['query' => ['nullable|string|max:100', 'Search text'], 'type' => $type, 'page' => ['nullable|integer|min:1|max:50', 'Page of 20']]],
            'project' => ['description' => 'Project details', 'permissions' => $read, 'params' => ['project_id' => $project]],
            'versions' => ['description' => 'Versions compatible with this server loader and Minecraft version', 'permissions' => $read, 'params' => ['project_id' => $project]],
            'installed' => ['description' => 'Installed projects', 'permissions' => $read, 'params' => ['type' => $type]],
            'updates' => ['description' => 'Installed projects with a newer compatible version', 'permissions' => $read, 'params' => ['type' => $type]],
            'install' => ['description' => 'Install a mod or plugin', 'write' => true, 'permissions' => [...$read, P::FileCreate], 'params' => ['project_id' => $project, 'version_id' => $version, 'type' => $type]],
            'update' => ['description' => 'Update an installed project', 'write' => true, 'permissions' => [...$read, P::FileCreate, P::FileUpdate, P::FileDelete], 'params' => ['project_id' => $project, 'version_id' => $version, 'type' => $type]],
            'remove' => ['description' => 'Uninstall a project', 'write' => true, 'permissions' => [...$read, P::FileUpdate, P::FileDelete], 'params' => ['project_id' => $project, 'type' => $type]],
        ];
    }

    public function run(string $action, array $params, User $user, ?Server $server): array
    {
        $service = app(MinecraftModrinthService::class);
        $loader = $service->getLoaderFromServer($server);
        if (!$loader) {
            $this->refuse('This server does not support Modrinth: its egg needs the "minecraft" tag, a loader tag and a mods or plugins feature.');
        }
        $context = ['loader' => $loader['name'], 'minecraft_version' => $service->getMinecraftVersion($server)];

        return match ($action) {
            'search' => $context + $this->search($service, $server, $params),
            'project' => $context + ['project' => $this->project($service, $params['project_id'])],
            'versions' => $context + ['versions' => array_map(fn ($v) => $this->summary($v), array_slice($service->getProjectVersions($params['project_id'], $server), 0, 10))],
            'installed' => $context + ['installed' => $service->getInstalledModsMetadata($server, $this->type($server, $params))],
            'updates' => $context + ['updates' => $this->updates($service, $server, $this->type($server, $params))],
            default => Cache::lock("mcp-bridge:modrinth:{$server->id}", 180)->block(5, fn () => $this->write($service, $action, $params, $server)),
        };
    }

    public function preview(string $action, array $params, User $user, ?Server $server): array
    {
        $service = app(MinecraftModrinthService::class);
        if (!$service->getLoaderFromServer($server)) {
            $this->refuse('This server does not support Modrinth.');
        }
        $plan = $this->plan($service, $action, $params, $server);
        $resolved = array_filter(['project_id' => $plan['project']['project_id'], 'version_id' => $plan['version']['id'] ?? null, 'type' => $plan['type']->value]);

        return ['params' => $resolved, 'preview' => array_filter([
            'action' => $action,
            'title' => $plan['project']['title'],
            'version' => $plan['version']['version_number'] ?? null,
            'file' => $plan['type']->getFolder() . '/' . ($plan['filename'] ?? $plan['installed']['filename']),
            'replaces' => $action === 'update' ? $plan['installed']['filename'] : null,
            'required_dependencies_not_installed_automatically' => collect($plan['version']['dependencies'] ?? [])->where('dependency_type', 'required')->pluck('project_id')->filter()->values()->all(),
        ])];
    }

    /** @param  array<string, mixed>  $params */
    private function plan(MinecraftModrinthService $service, string $action, array $params, Server $server): array
    {
        $type = $this->type($server, $params);
        $project = $this->project($service, $params['project_id']);
        $installed = $service->getInstalledMod($server, $type, $project['project_id']);

        if ($action === 'install' && $installed) {
            $this->refuse('Already installed. Use update.');
        }
        if ($action !== 'install' && !$installed) {
            $this->refuse('Not installed through Modrinth on this server.');
        }
        $plan = compact('type', 'project', 'installed');
        if ($action === 'remove') {
            return $plan;
        }

        $versions = $service->getProjectVersions($project['project_id'], $server);
        $version = empty($params['version_id'])
            ? (collect($versions)->firstWhere('version_type', 'release') ?? $versions[0] ?? null)
            : collect($versions)->firstWhere('id', $params['version_id']);
        if (!$version) {
            $this->refuse('No version compatible with this server loader and Minecraft version.');
        }
        if ($installed && $installed['version_id'] === $version['id']) {
            $this->refuse('That version is already installed.');
        }

        $file = collect($version['files'] ?? [])->firstWhere('primary', true);
        if (!$file || !str_starts_with($file['url'], 'https://cdn.modrinth.com/')) {
            $this->refuse('This version has no downloadable primary file on the Modrinth CDN.');
        }
        $filename = $this->safeFilename($file['filename']);

        // Never overwrite a file this plugin does not track.
        if ((!$installed || $installed['filename'] !== $filename) && $service->fileExists($server, $type->getFolder(), $filename)) {
            $this->refuse("A file named $filename already exists and is not tracked by Modrinth.", 409);
        }

        return $plan + ['version' => $version, 'filename' => $filename, 'url' => $file['url']];
    }

    /**
     * Same steps as the plugin page (MinecraftModrinthProjectPage), using only public service methods.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function write(MinecraftModrinthService $service, string $action, array $params, Server $server): array
    {
        $plan = $this->plan($service, $action, $params, $server);
        ['type' => $type, 'project' => $project, 'installed' => $old] = $plan;
        $folder = $type->getFolder();

        if ($action === 'remove') {
            $service->deleteFile($server, $folder, $this->safeFilename($old['filename']));
            $clean = $service->removeModMetadata($server, $type, $project['project_id']);

            return ['removed' => $project['title'], 'file' => "$folder/{$old['filename']}", 'metadata_updated' => $clean, 'restart_required' => true];
        }

        $new = $plan['filename'];
        $service->downloadFile($server, $plan['url'], $folder, $new);

        $save = fn (string $versionId, string $versionNumber, string $filename) => $service->saveModMetadata($server, $type, $project['project_id'], $project['slug'], $project['title'], $versionId, $versionNumber, $filename, $project['author'] ?? null);

        if (!$save($plan['version']['id'], $plan['version']['version_number'], $new)) {
            if (!$old || $old['filename'] !== $new) {
                $service->deleteFile($server, $folder, $new);
            }
            $this->refuse('Could not save the Modrinth metadata; the download was rolled back.', 502);
        }

        if ($old && $old['filename'] !== $new) {
            try {
                $service->deleteFile($server, $folder, $this->safeFilename($old['filename']));
            } catch (Exception $exception) {
                report($exception);
                $service->deleteFile($server, $folder, $new);
                $save($old['version_id'], $old['version_number'], $old['filename']);
                $this->refuse('Could not delete the old file; the update was rolled back.', 502);
            }
        }

        return [$action === 'update' ? 'updated' : 'installed' => $project['title'], 'version' => $plan['version']['version_number'], 'file' => "$folder/$new", 'restart_required' => true];
    }

    private function safeFilename(string $name): string
    {
        if ($name === '' || $name === '.' || str_contains($name, '..') || strpbrk($name, "/\\\0") !== false) {
            $this->refuse('Unsafe file name.');
        }

        return $name;
    }

    /** @param  array<string, mixed>  $params */
    private function type(Server $server, array $params): ModrinthProjectType
    {
        $types = ModrinthProjectType::fromServer($server);
        $wanted = empty($params['type']) ? ($types[0] ?? null) : ModrinthProjectType::from($params['type']);
        if (!$wanted || !in_array($wanted, $types, true)) {
            $this->refuse('This server does not support that project type.');
        }

        return $wanted;
    }

    /** @return array<string, mixed> */
    private function project(MinecraftModrinthService $service, string $id): array
    {
        // The plugin exposes project lookup through its bulk "installed" helper.
        $found = $service->getInstalledModsFromModrinth([['project_id' => $id, 'project_slug' => $id, 'project_title' => $id, 'installed_at' => '']])[0] ?? null;
        if (!$found || !empty($found['unavailable'])) {
            $this->refuse('Modrinth project not found.', 404);
        }

        return [
            'project_id' => $found['id'],
            'slug' => $found['slug'],
            'title' => $found['title'],
            'type' => $found['project_type'] ?? null,
            'author' => $found['author'] ?? null,
            'description' => Str::limit($found['description'] ?? '', 300),
            'downloads' => $found['downloads'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function search(MinecraftModrinthService $service, Server $server, array $params): array
    {
        $result = $service->getProjects($server, $this->type($server, $params), (int) ($params['page'] ?? 1), $params['query'] ?? null);

        return ['total' => $result['total_hits'], 'results' => array_map(fn ($hit) => [
            'project_id' => $hit['project_id'],
            'title' => $hit['title'],
            'description' => Str::limit($hit['description'] ?? '', 120),
            'downloads' => $hit['downloads'] ?? null,
        ], $result['hits'])];
    }

    /** @return array<int, array<string, mixed>> */
    private function updates(MinecraftModrinthService $service, Server $server, ModrinthProjectType $type): array
    {
        $installed = $service->getInstalledModsMetadata($server, $type);
        $versions = $service->getProjectVersionsBulk(array_column($installed, 'project_id'), $server);

        $updates = [];
        foreach ($installed as $mod) {
            $available = $versions[$mod['project_id']] ?? [];
            if ($service->isUpdateAvailable($mod, $available)) {
                $updates[] = ['project_id' => $mod['project_id'], 'title' => $mod['project_title'], 'installed' => $mod['version_number'], 'available' => $available[0]['version_number'], 'version_id' => $available[0]['id']];
            }
        }

        return $updates;
    }

    /** @return array<string, mixed> */
    private function summary(array $version): array
    {
        return [
            'version_id' => $version['id'],
            'version' => $version['version_number'],
            'channel' => $version['version_type'] ?? null,
            'published' => substr($version['date_published'] ?? '', 0, 10),
            'loaders' => $version['loaders'] ?? [],
            'required_dependencies' => collect($version['dependencies'] ?? [])->where('dependency_type', 'required')->pluck('project_id')->filter()->values()->all(),
        ];
    }
}
