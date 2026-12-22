<?php

namespace Estcool9\McpBridge\Mcp;

use App\Exceptions\Http\Server\ServerStateConflictException;
use App\Models\Server;
use App\Models\User;
use Estcool9\McpBridge\Adapters\Adapter;
use Estcool9\McpBridge\Gateway;
use Estcool9\McpBridge\Models\Grant;
use Estcool9\McpBridge\OAuth\Urls;
use Estcool9\McpBridge\Policy;
use Estcool9\McpBridge\Refused;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The tools of one connected app. Built again for every request, so a revoked permission, a disabled
 * plugin or a lost server access applies immediately.
 */
class Tools
{
    public function __construct(private Gateway $gateway) {}

    /** @return array<int, array<string, mixed>> */
    public function definitions(Grant $grant, User $user): array
    {
        $tools = [
            $this->tool('discover_capabilities', 'Servers you may use, plugin status and allowed actions. Call this first.', [], false),
        ];
        foreach ($this->available($grant, $user) as $adapterId => [$adapter, $actions]) {
            foreach ([false, true] as $write) {
                $set = array_filter($actions, fn ($a) => ($a['write'] ?? false) === $write);
                if (!$set) {
                    continue;
                }
                $help = implode('; ', array_map(fn ($name, $a) => "$name(" . implode(', ', array_map(fn ($p, $rule) => $p . (str_starts_with($rule[0], 'required') ? '' : '?') . " = {$rule[1]}", array_keys($a['params'] ?? []), $a['params'] ?? [])) . "): {$a['description']}", array_keys($set), $set));

                $properties = ['action' => ['type' => 'string', 'enum' => array_keys($set)]];
                if ($adapter->scope === 'server') {
                    $properties['server'] = ['type' => 'string', 'description' => 'Server id from discover_capabilities'];
                }
                $properties['params'] = ['type' => 'object', 'description' => 'Parameters of the action'];
                if ($write) {
                    $properties['approval_id'] = ['type' => 'string', 'description' => 'Only after the user approved the request in the Panel'];
                }

                $tools[] = $this->tool(
                    "{$adapterId}_" . ($write ? 'change' : 'read'),
                    $adapter->label() . ($write ? ' changes, each approved by the user in the Panel. ' : '. ') . $help,
                    $properties,
                    $write,
                    $adapter->scope === 'server' ? ['action', 'server'] : ['action'],
                );
            }
        }

        return $tools;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|null null when there is no such tool
     */
    public function call(Grant $grant, User $user, string $name, array $arguments): ?array
    {
        $available = $this->available($grant, $user);
        if ($name === 'discover_capabilities') {
            return $this->reply($this->discover($grant, $user, $available));
        }
        if (!preg_match('/^([a-z_]+)_(read|change)$/', $name, $match) || !isset($available[$match[1]])) {
            return null;
        }
        [$adapter, $actions] = $available[$match[1]];
        $write = $match[2] === 'change';

        try {
            $action = $arguments['action'] ?? null;
            if (!is_string($action) || !isset($actions[$action]) || ($actions[$action]['write'] ?? false) !== $write) {
                throw new Refused('This app is not allowed to run that action.', 403);
            }
            $params = $arguments['params'] ?? [];
            if (!is_array($params)) {
                throw new Refused('params must be an object.');
            }

            $server = $adapter->scope === 'server' ? $this->server($grant, $user, $arguments['server'] ?? null) : null;
            if ($server && "{$adapter->id}.$action" !== 'core.status') {
                $server->validateCurrentState();
            }

            $approval = is_string($arguments['approval_id'] ?? null) && $arguments['approval_id'] !== '' ? $arguments['approval_id'] : null;
            $out = $this->gateway->run($adapter, $action, $params, $user, $server, $approval, $grant->id, $grant->client->name);

            if (isset($out['pending'])) {
                return $this->reply([
                    'approval_required' => true,
                    'approval_id' => $out['pending']['id'],
                    'approval_url' => Urls::base() . '/ai-agents',
                    'expires_at' => $out['pending']['expires_at'],
                    'preview' => $out['pending']['preview'],
                    'next' => 'Show the preview and approval_url to the user. Once they approved, repeat the exact same call with approval_id. You cannot approve it yourself.',
                ]);
            }

            return $this->reply($out['result']);
        } catch (Refused $exception) {
            return $this->reply($exception->getMessage(), true);
        } catch (ValidationException $exception) {
            return $this->reply(implode(' ', $exception->validator->errors()->all()), true);
        } catch (ServerStateConflictException $exception) {
            return $this->reply($exception->getMessage(), true);
        } catch (Throwable $exception) {
            report($exception);

            // Exception texts can carry addresses or credentials of the services behind the Panel.
            return $this->reply('The Panel could not complete that action. Its log has the details.', true);
        }
    }

    /** @return array<string, array{0: Adapter, 1: array<string, array<string, mixed>>}> */
    private function available(Grant $grant, User $user): array
    {
        $servers = $this->servers($grant, $user)->get();
        $found = [];
        foreach ($this->gateway->mcpAdapters() as $adapter) {
            $status = $adapter->status();
            if (!in_array($status, ['ready', 'untested'], true)) {
                continue;
            }
            $actions = array_filter($adapter->actions(), function ($action, $name) use ($adapter, $grant, $user, $servers, $status) {
                $full = "{$adapter->id}.$name";

                return in_array($full, $grant->actions, true)
                    && (!($action['write'] ?? false) || ($status === 'ready' && Policy::allows($full)))
                    && ($adapter->scope !== 'server' || $servers->contains(fn (Server $s) => $this->gateway->permitted($user, $action, $s)));
            }, ARRAY_FILTER_USE_BOTH);
            if ($actions) {
                $found[$adapter->id] = [$adapter, $actions];
            }
        }

        return $found;
    }

    private function discover(Grant $grant, User $user, array $available): array
    {
        return [
            'panel' => (string) config('app.name'),
            'panel_version' => config('app.version'),
            'approval_url' => Urls::base() . '/ai-agents',
            'servers' => $this->servers($grant, $user)->get()->map(fn (Server $s) => ['id' => $s->uuid_short, 'name' => $s->name, 'suspended' => $s->isSuspended()])->all(),
            'plugins' => collect($this->gateway->mcpAdapters())->map(fn (Adapter $a) => [
                'id' => $a->id,
                'name' => $a->label(),
                'status' => $a->status(),
                'allowed_actions' => array_keys($available[$a->id][1] ?? []),
            ])->all(),
        ];
    }

    /** Servers the user chose for this app and can still access. */
    private function servers(Grant $grant, User $user): \Illuminate\Database\Eloquent\Builder
    {
        return $user->accessibleServers()->whereIn('servers.uuid', $grant->servers)->orderBy('servers.name');
    }

    private function server(Grant $grant, User $user, mixed $id): Server
    {
        $server = is_string($id) ? $this->servers($grant, $user)->get()->first(fn (Server $s) => $s->uuid === $id || $s->uuid_short === $id) : null;

        return $server ?? throw new Refused('Server not found, or not allowed for this app.', 404);
    }

    private function tool(string $name, string $description, array $properties, bool $write, array $required = []): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'inputSchema' => ['type' => 'object', 'properties' => (object) $properties, 'required' => $required, 'additionalProperties' => false],
            'annotations' => ['readOnlyHint' => !$write, 'destructiveHint' => $write, 'openWorldHint' => true],
        ];
    }

    private function reply(mixed $value, bool $isError = false): array
    {
        $text = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError];
    }
}
