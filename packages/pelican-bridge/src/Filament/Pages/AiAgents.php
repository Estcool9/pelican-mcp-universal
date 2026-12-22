<?php

namespace Estcool9\McpBridge\Filament\Pages;

use App\Models\ActivityLog;
use App\Models\Server;
use Estcool9\McpBridge\Agents;
use Estcool9\McpBridge\Approvals;
use Estcool9\McpBridge\Gateway;
use Estcool9\McpBridge\Models\Grant;
use Estcool9\McpBridge\Refused;
use Estcool9\McpBridge\OAuth\Urls;
use Estcool9\McpBridge\Settings;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Schema;

/** Everything a user or administrator needs, without a terminal. Every method checks who is calling. */
class AiAgents extends Page
{
    protected static ?string $slug = 'ai-agents';

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-plug-connected';

    protected static ?string $title = 'AI agents (MCP)';

    protected string $view = 'mcp-bridge::ai-agents';

    public bool $enabled = false;

    public bool $overLimit = false;

    /** @var string[] */
    public array $actions = [];

    /** @var string[] read actions that are on */
    public array $reads = [];

    public function mount(): void
    {
        $this->enabled = Settings::enabled();
        $this->actions = Settings::actions();
        $this->overLimit = Settings::overLimit();
        $this->reads = array_values(array_diff($this->known(false), Settings::blocked()));
    }

    public function save(): void
    {
        abort_unless(user()->isRootAdmin(), 403);

        $known = $this->known(true);
        // Keeps what is not listed here, such as the core.* actions of the standalone MCP server or "*".
        $hidden = array_diff(Settings::actions(), $known, ['*']);
        $this->actions = array_values(array_intersect($known, $this->actions));

        $this->reads = array_values(array_intersect($this->known(false), $this->reads));
        Settings::save($this->enabled, [...$hidden, ...$this->actions], array_values(array_diff($this->known(false), $this->reads)), $this->overLimit);
        Notification::make()->title('Saved')->success()->send();
    }

    /** @return string[] read or write actions of the installed adapters */
    private function known(bool $write): array
    {
        $known = [];
        foreach (app(Gateway::class)->mcpAdapters() as $adapter) {
            if (in_array($adapter->status(), ['ready', 'untested'], true)) {
                foreach ($adapter->actions() as $name => $action) {
                    if (($action['write'] ?? false) === $write) {
                        $known[] = "{$adapter->id}.$name";
                    }
                }
            }
        }

        return $known;
    }

    public function decide(string $id, bool $approve): void
    {
        app(Approvals::class)->decide($id, user()->id, $approve);
        Notification::make()->title($approve ? 'Approved once' : 'Denied')->success()->send();
    }

    public function revoke(int $id): void
    {
        Grant::whereKey($id)->when(!user()->isRootAdmin(), fn ($q) => $q->where('user_id', user()->id))->delete();
        Notification::make()->title('Access revoked')->success()->send();
    }

    public function toggleAuto(int $id): void
    {
        // Only the person whose account the application acts as, not even another administrator.
        $grant = Grant::where('user_id', user()->id)->findOrFail($id);
        $grant->forceFill(['auto_approve' => !$grant->auto_approve])->save();
    }

    public function toggleEula(int $id): void
    {
        // A licence is accepted by the person it binds, so only the owner of the connection.
        $grant = Grant::where('user_id', user()->id)->findOrFail($id);
        $grant->forceFill(['accept_eula' => !$grant->accept_eula])->save();
    }

    public function undo(int $id): void
    {
        $log = ActivityLog::where('event', 'like', 'mcp-bridge:%')
            ->when(!user()->isRootAdmin(), fn ($q) => $q->where('actor_type', user()->getMorphClass())->where('actor_id', user()->id))
            ->findOrFail($id);
        try {
            $server = user()->accessibleServers()->where('servers.uuid', $log->properties['server'] ?? null)->first() ?? throw new Refused('That server is gone.', 404);
            app(Gateway::class)->undo($log->properties['undo'] ?? throw new Refused('This change cannot be undone.'), user(), $server);
            Notification::make()->title('Undone')->success()->send();
        } catch (Refused $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
        }
    }

    public function revokeAll(): void
    {
        Grant::where('user_id', user()->id)->delete();
        Notification::make()->title('All your applications are disconnected')->success()->send();
    }

    public function unpair(string $name): void
    {
        abort_unless(user()->isRootAdmin(), 403);
        Agents::unpair($name);
        Notification::make()->title('Agent removed')->success()->send();
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $admin = user()->isRootAdmin();
        $migrated = Schema::hasTable('mcp_bridge_grants');
        $pending = array_filter(app(Approvals::class)->forUser(user()->id), fn ($a) => $a['status'] === 'pending');
        $grants = $migrated ? Grant::with(['client', 'user'])->where('expires_at', '>', now())->when(!$admin, fn ($q) => $q->where('user_id', user()->id))->latest('id')->get() : collect();
        $names = Server::whereIn('uuid', $grants->flatMap->servers->merge(array_column($pending, 'server'))->filter()->reject(fn ($uuid) => $uuid === Grant::ALL_SERVERS)->unique())->pluck('name', 'uuid');

        // One block per permission category (the Panel's own actions) or plugin.
        $groups = [];
        foreach (app(Gateway::class)->mcpAdapters() as $adapter) {
            $status = $adapter->status();
            if (!in_array($status, ['ready', 'untested'], true)) {
                $groups[$adapter->pluginId] = ['status' => $status, 'reads' => [], 'writes' => []];

                continue;
            }
            foreach ($adapter->actions() as $name => $action) {
                $label = $action['group'] ?? $adapter->label();
                $groups[$label] ??= ['status' => $status, 'reads' => [], 'writes' => []];
                $write = $action['write'] ?? false;
                if (!$write || $status === 'ready') {
                    $groups[$label][$write ? 'writes' : 'reads']["{$adapter->id}.$name"] = $action['description'];
                }
            }
        }

        $history = ActivityLog::with('actor')->where('event', 'like', 'mcp-bridge:%')
            ->when(!$admin, fn ($q) => $q->where('actor_type', user()->getMorphClass())->where('actor_id', user()->id))
            ->latest('timestamp')->limit(20)->get();

        return [
            'admin' => $admin,
            'url' => Urls::mcp(),
            'on' => Settings::enabled(),
            'problems' => $this->problems($migrated),
            'pending' => $pending,
            'grants' => $grants,
            'names' => $names,
            'groups' => $groups,
            'history' => $history,
            'historyServers' => Server::whereIn('uuid', $history->map(fn ($l) => $l->properties['server'] ?? null)->filter()->unique())->pluck('name', 'uuid'),
            'mine' => user()->accessibleServers()->orderBy('servers.name')->limit(50)->pluck('servers.name'),
            'paired' => $admin ? Agents::all() : [],
        ];
    }

    /** @return string[] */
    private function problems(bool $migrated): array
    {
        $url = parse_url(Urls::base()) ?: [];
        $local = in_array($url['host'] ?? '', ['localhost', '127.0.0.1'], true);
        $problems = [];

        if (!$migrated) {
            $problems[] = 'The plugin tables are missing. Uninstall and install the plugin again from Admin › Plugins.';
        }
        if (($url['scheme'] ?? '') !== 'https' && !$local) {
            $problems[] = 'The Panel URL (' . Urls::base() . ') is not https. AI clients refuse to sign in over plain http. Set the https address in Admin › Settings.';
        }
        if (($url['host'] ?? '') !== request()->getHost()) {
            $problems[] = 'You reach the Panel at ' . request()->getHost() . ' but its configured URL is ' . Urls::base() . '. AI clients use the configured one.';
        } elseif (($url['scheme'] ?? '') === 'https' && !request()->isSecure()) {
            $problems[] = 'The Panel does not see HTTPS behind your reverse proxy. Add the proxy under Admin › Settings › Trusted proxies.';
        }
        if (trim($url['path'] ?? '', '/') !== '') {
            $problems[] = 'A Panel URL with a sub-folder is not supported: OAuth discovery needs the domain root.';
        }
        if (config('cache.default') === 'array') {
            $problems[] = 'The cache driver is "array": approvals would be forgotten immediately. Choose file or redis in Admin › Settings.';
        }

        return $problems;
    }
}
