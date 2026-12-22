<?php

namespace Estcool9\McpBridge\Mcp;

use App\Exceptions\DisplayException;
use App\Exceptions\Http\Server\ServerStateConflictException;
use App\Models\Server;
use App\Models\User;
use Estcool9\McpBridge\Adapters\Adapter;
use Estcool9\McpBridge\Gateway;
use Estcool9\McpBridge\Models\Grant;
use Estcool9\McpBridge\OAuth\Urls;
use Estcool9\McpBridge\Policy;
use Estcool9\McpBridge\Refused;
use Estcool9\McpBridge\Text;
use Illuminate\Http\Client\ConnectionException;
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
            $this->tool('discover_capabilities', 'List the servers you may use (search by name or id, 50 per page) and the state of plugins. Call this first.', ['search' => ['type' => 'string'], 'page' => ['type' => 'integer']], false),
        ];
        foreach ($this->available($grant, $user) as $adapterId => [$adapter, $actions]) {
            array_push($tools, ...($adapterId === 'core' ? $this->namedTools($actions) : $this->groupedTools($adapter, $actions)));
        }

        return $tools;
    }

    /** The Panel's own tools: one per task, with flat, typed parameters. */
    private function namedTools(array $actions): array
    {
        $tools = [];
        foreach (collect($actions)->groupBy('tool', true) as $tool => $set) {
            $set = $set->all();
            $first = reset($set);
            $write = $first['write'];
            $verbs = array_filter(array_column($set, 'verb'));
            $properties = [];
            $required = [];
            if (($first['scope'] ?? 'server') === 'server') {
                $properties['server'] = ['type' => 'string', 'description' => 'Server id'];
                $required[] = 'server';
            }
            if ($verbs) {
                $properties['action'] = ['type' => 'string', 'enum' => array_values($verbs)];
                $required[] = 'action';
            }
            foreach ($first['params'] as $name => $param) {
                $properties[$name] = ($param[2] ?? ['type' => match (true) {
                    str_contains($param[0], 'integer') => 'integer',
                    str_contains($param[0], 'boolean') => 'boolean',
                    default => 'string',
                }]) + ['description' => $param[1]];
                if (str_starts_with($param[0], 'required')) {
                    $required[] = $name;
                }
            }
            if ($write) {
                $properties['approval_id'] = ['type' => 'string', 'description' => 'Only after the user approved in the Panel'];
            }
            $description = $verbs ? 'Start, stop, restart or force stop the server, and report the state reached' : $first['description'];
            $tools[] = $this->tool($tool, $description . ($write ? '. Needs approval.' : '.'), $properties, $write, $required);
        }

        return $tools;
    }

    /** Plugin adapters: a read tool and a change tool each, so a new plugin needs no code here. */
    private function groupedTools(Adapter $adapter, array $actions): array
    {
        $tools = [];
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
                "{$adapter->id}_" . ($write ? 'change' : 'read'),
                $adapter->label() . ($write ? ' changes, each approved by the user in the Panel. ' : '. ') . $help,
                $properties,
                $write,
                $adapter->scope === 'server' ? ['action', 'server'] : ['action'],
            );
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
            return $this->reply($this->discover($grant, $user, $available, $arguments));
        }

        $action = null;
        $core = array_filter($available['core'][1] ?? [], fn ($a) => $a['tool'] === $name);
        if ($core) {
            $adapter = $available['core'][0];
            $verb = $arguments['action'] ?? null;
            $action = isset(reset($core)['verb']) ? (is_string($verb) && isset($core[$verb]) ? $verb : '') : array_key_first($core);
            $actions = $core;
            $params = array_diff_key($arguments, ['server' => 1, 'approval_id' => 1] + (isset(reset($core)['verb']) ? ['action' => 1] : []));
            $write = reset($core)['write'];
        } elseif (preg_match('/^([a-z_]+)_(read|change)$/', $name, $match) && $match[1] !== 'core' && isset($available[$match[1]])) {
            [$adapter, $actions] = $available[$match[1]];
            $write = $match[2] === 'change';
            $action = $arguments['action'] ?? null;
            $params = $arguments['params'] ?? [];
        } else {
            return null;
        }

        try {
            if (!is_string($action) || !isset($actions[$action]) || ($actions[$action]['write'] ?? false) !== $write) {
                throw new Refused('This app is not allowed to run that action.', 403);
            }
            if (!is_array($params)) {
                throw new Refused('params must be an object.');
            }

            $scope = $actions[$action]['scope'] ?? $adapter->scope;
            $server = $scope === 'server' ? $this->server($grant, $user, $arguments['server'] ?? null) : null;
            if ($server && !($actions[$action]['any_state'] ?? false)) {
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
                    'preview' => Text::short($out['pending']['preview']),
                    'next' => 'Show the preview and approval_url to the user. Once they approved, repeat the exact same call with approval_id. You cannot approve it yourself.',
                ]);
            }

            // A server the app created is one it may follow.
            if ($adapter->id === 'core' && $action === 'create') {
                if (!$grant->allServers()) {
                    $grant->forceFill(['servers' => [...$grant->servers, $out['result']['uuid']]])->save();
                }
                unset($out['result']['uuid']);
            }

            return $this->reply($out['result']);
        } catch (ConnectionException) {
            return $this->reply('The node (Wings) did not answer. Nothing can be assumed about the result: check the state before retrying.', true);
        } catch (DisplayException $exception) {
            return $this->reply($exception->getMessage(), true);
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
                    && (($action['write'] ?? false) ? $status === 'ready' && Policy::allows($full) : Policy::allowsRead($full))
                    && (!isset($action['user_can']) || $user->can($action['user_can']))
                    && (($action['scope'] ?? $adapter->scope) !== 'server' || $servers->contains(fn (Server $s) => $this->gateway->permitted($user, $action, $s)));
            }, ARRAY_FILTER_USE_BOTH);
            if ($actions) {
                $found[$adapter->id] = [$adapter, $actions];
            }
        }

        return $found;
    }

    private function discover(Grant $grant, User $user, array $available, array $arguments): array
    {
        $search = is_string($arguments['search'] ?? null) ? mb_strtolower($arguments['search']) : '';
        $page = max(1, (int) ($arguments['page'] ?? 1));
        $servers = $this->servers($grant, $user)->get()->filter(fn (Server $s) => $search === '' || str_contains(mb_strtolower("$s->name $s->uuid_short $s->uuid"), $search))->values();

        return [
            'panel' => (string) config('app.name'),
            'panel_version' => config('app.version'),
            'approval_url' => Urls::base() . '/ai-agents',
            'servers' => $servers->forPage($page, 50)->map(fn (Server $s) => ['id' => $s->uuid_short, 'name' => $s->name] + ($s->status ? ['status' => $s->status->value] : []) + ($s->isSuspended() ? ['suspended' => true] : []))->values()->all(),
            'servers_total' => $servers->count(),
            ...($grant->accept_eula ? ['minecraft_eula' => 'The user has accepted the Minecraft EULA (https://aka.ms/MinecraftEULA): on Minecraft servers you create for them, set eula=true in eula.txt without asking again.'] : []),
            // Core actions are the tools themselves; only plugins need their state spelled out.
            'plugins' => collect($this->gateway->adapters())->map(fn (Adapter $a) => ['id' => $a->id, 'status' => $a->status()] + (isset($available[$a->id]) ? ['allowed' => array_keys($available[$a->id][1])] : []))->all(),
        ];
    }

    /** Servers the user chose for this app and can still access. */
    private function servers(Grant $grant, User $user): \Illuminate\Database\Eloquent\Builder
    {
        // The user's own access still applies, whatever was granted.
        return $user->accessibleServers()
            ->when(!$grant->allServers(), fn ($query) => $query->whereIn('servers.uuid', $grant->servers))
            ->orderBy('servers.name');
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
