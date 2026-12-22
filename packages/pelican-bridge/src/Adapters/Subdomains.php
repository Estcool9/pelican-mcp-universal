<?php

namespace Estcool9\McpBridge\Adapters;

use App\Enums\SubuserPermission as P;
use App\Models\Server;
use App\Models\User;
use Boy132\Subdomains\Models\CloudflareDomain;
use Boy132\Subdomains\Models\Subdomain;
use Boy132\Subdomains\Rules\NotOnBlacklist;
use Boy132\Subdomains\Services\SubdomainService;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class Subdomains extends Adapter
{
    public string $id = 'subdomains';

    public string $pluginId = 'subdomains';

    public string $min = '1.3.0';

    public string $below = '1.5.0';

    public function actions(): array
    {
        $name = 'string|max:63|regex:/^[A-Za-z0-9]([A-Za-z0-9_-]*[A-Za-z0-9])?$/';
        $id = ['required|integer', 'Subdomain id from list'];

        // The plugin itself only asks for server access; network permissions are required on top here.
        return [
            'options' => ['description' => 'Domains, record types and the limit for this server', 'permissions' => [P::AllocationRead]],
            'list' => ['description' => 'Subdomains of this server', 'permissions' => [P::AllocationRead]],
            'create' => ['description' => 'Create a DNS record', 'write' => true, 'permissions' => [P::AllocationCreate], 'params' => ['name' => ["required|$name", 'Label'], 'domain_id' => ['required|integer', 'From options'], 'record_type' => ['required|in:A,AAAA,CNAME,SRV', 'From options']]],
            'update' => ['description' => 'Rename a subdomain or change its record type', 'write' => true, 'permissions' => [P::AllocationUpdate], 'params' => ['id' => $id, 'name' => ["nullable|$name", 'New label'], 'record_type' => ['nullable|in:A,AAAA,CNAME,SRV', 'New type']]],
            'delete' => ['description' => 'Delete a subdomain and its DNS record', 'write' => true, 'permissions' => [P::AllocationDelete], 'params' => ['id' => $id]],
        ];
    }

    public function preview(string $action, array $params, User $user, ?Server $server): array
    {
        $current = $action === 'create' ? null : $this->owned($server, $params['id']);
        $preview = ['action' => $action, 'current' => $current ? $this->summary($current) : null];

        if ($action !== 'delete') {
            [$data, $domain] = $this->checked($server, $params, $current);
            $preview['record'] = ['fqdn' => $data['name'] . '.' . $domain->nameWithPrefix(), 'type' => $data['record_type']];
        }

        return ['params' => $params, 'preview' => array_filter($preview)];
    }

    public function run(string $action, array $params, User $user, ?Server $server): array
    {
        if ($action === 'options') {
            return [
                'limit' => (int) ($server->subdomain_limit ?? 0),
                'used' => Subdomain::where('server_id', $server->id)->count(),
                'domains' => CloudflareDomain::availableDomains($server)->map(fn ($domain) => ['domain_id' => $domain->id, 'name' => $domain->nameWithPrefix(), 'record_types' => $domain->availableRecordTypes($server)->map(fn ($t) => $t->value)->values()])->values(),
            ];
        }
        if ($action === 'list') {
            return ['subdomains' => Subdomain::where('server_id', $server->id)->limit(100)->get()->map(fn ($s) => $this->summary($s))->all()];
        }

        // The lock keeps two requests from both passing the limit check.
        return Cache::lock("mcp-bridge:subdomains:{$server->id}", 30)->block(5, function () use ($action, $params, $server) {
            if ($action === 'delete') {
                $subdomain = $this->owned($server, $params['id']);
                $summary = $this->summary($subdomain);
                $subdomain->delete();

                return ['deleted' => $summary, 'note' => 'The plugin does not report Cloudflare errors on delete: check the DNS zone.'];
            }

            $current = $action === 'update' ? $this->owned($server, $params['id']) : null;
            [$data] = $this->checked($server, $params, $current);
            $previous = $current?->only(['name', 'record_type']);

            try {
                $subdomain = app(SubdomainService::class)->handle($data, $current);
            } catch (Exception $exception) {
                $token = (string) config('subdomains.token');
                $reason = $token === '' ? $exception->getMessage() : str_replace($token, '[redacted]', $exception->getMessage());
                Log::warning("MCP Bridge: subdomain $action failed: $reason");
                if ($previous) {
                    $current->forceFill($previous)->saveQuietly();
                }
                $this->refuse("DNS provider error: $reason", 502);
            }

            return [$action === 'create' ? 'created' : 'updated' => $this->summary($subdomain)];
        });
    }

    /**
     * The checks the plugin's form makes, which live in the UI and not in SubdomainService.
     *
     * @param  array<string, mixed>  $params
     * @return array{0: array<string, mixed>, 1: CloudflareDomain}
     */
    private function checked(Server $server, array $params, ?Subdomain $current): array
    {
        if (!$current && Subdomain::where('server_id', $server->id)->count() >= (int) ($server->subdomain_limit ?? 0)) {
            $this->refuse('Subdomain limit reached for this server.', 403);
        }

        $domainId = (int) ($current->domain_id ?? $params['domain_id']);
        $domain = CloudflareDomain::availableDomains($server)->firstWhere('id', $domainId);
        if (!$domain) {
            $this->refuse('That domain is not available for this server.', 403);
        }

        $type = $params['record_type'] ?? $current->record_type->value;
        if (!$domain->availableRecordTypes($server)->contains(fn ($t) => $t->value === $type)) {
            $this->refuse("Record type $type is not available for this server on that domain.");
        }

        $name = $params['name'] ?? $current->name;
        if (Validator::make(['name' => $name], ['name' => [new NotOnBlacklist()]])->fails()) {
            $this->refuse('That name is blacklisted by the Panel administrator.', 403);
        }
        if (Subdomain::where('name', $name)->when($current, fn ($q) => $q->whereKeyNot($current->id))->exists()) {
            $this->refuse('That name is already taken.', 409);
        }

        $data = ['name' => $name, 'record_type' => $type, 'domain_id' => $domain->id, 'server_id' => $server->id];

        return [$data, $domain];
    }

    private function owned(Server $server, mixed $id): Subdomain
    {
        return Subdomain::where('server_id', $server->id)->find((int) $id) ?? $this->refuse('Subdomain not found on this server.', 404);
    }

    /** @return array<string, mixed> */
    private function summary(Subdomain $subdomain): array
    {
        return ['id' => $subdomain->id, 'fqdn' => $subdomain->getLabel(), 'type' => $subdomain->record_type->value, 'synced' => $subdomain->cloudflare_id !== null];
    }
}
