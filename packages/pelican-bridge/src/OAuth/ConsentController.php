<?php

namespace Estcool9\McpBridge\OAuth;

use App\Models\User;
use Estcool9\McpBridge\Gateway;
use Estcool9\McpBridge\Models\Client;
use Estcool9\McpBridge\Models\Grant;
use Estcool9\McpBridge\Policy;
use Estcool9\McpBridge\Settings;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** The browser side: signed in with the normal Panel login, the user picks servers and permissions. */
class ConsentController extends Controller
{
    private const SESSION = 'mcp-bridge.authorizations';

    public function __construct(private Gateway $gateway) {}

    public function show(Request $request): mixed
    {
        if (!Settings::enabled()) {
            return $this->problem('The administrator has not enabled MCP on this Panel.');
        }

        // Problems with the client or redirect URI are shown here, never redirected (RFC 9700 4.11).
        $client = Client::where('client_id', (string) $request->query('client_id'))->first();
        if (!$client) {
            return $this->problem('Unknown application. Remove it from your AI client and add it again.');
        }
        $redirect = $request->query('redirect_uri');
        if (!is_string($redirect) || !OAuthController::matchesRedirect($client, $redirect)) {
            return $this->problem('This redirect address is not registered for the application.');
        }
        if ($request->query('response_type') !== 'code' || $request->query('code_challenge_method') !== 'S256'
            || !is_string($challenge = $request->query('code_challenge')) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge)) {
            return $this->problem('The application sent an invalid request: PKCE (S256) is required.');
        }
        if (($resource = $request->query('resource')) !== null && !OAuthController::isResource($resource)) {
            return $this->problem('The application asked for another server than this Panel. Check the MCP address you added.');
        }

        /** @var User $user */
        $user = $request->user();
        $state = $request->query('state');
        $id = Str::random(32);
        $pending = array_slice((array) $request->session()->get(self::SESSION, []), -4, null, true);
        $pending[$id] = ['user' => $user->id, 'client' => $client->id, 'redirect_uri' => $redirect, 'challenge' => $challenge, 'state' => is_string($state) ? substr($state, 0, 2048) : null, 'expires' => time() + 600];
        $request->session()->put(self::SESSION, $pending);

        return $this->page('mcp-bridge::consent', [
            'id' => $id,
            'client' => $client,
            'user' => $user,
            'target' => parse_url($redirect, PHP_URL_HOST) ?: parse_url($redirect, PHP_URL_SCHEME) . ':',
            'servers' => $user->accessibleServers()->orderBy('servers.name')->limit(200)->get(),
            'groups' => $this->groups(),
        ]);
    }

    public function decide(Request $request): mixed
    {
        $id = (string) $request->input('request');
        $all = (array) $request->session()->get(self::SESSION, []);
        $pending = $all[$id] ?? null;
        /** @var User $user */
        $user = $request->user();
        unset($all[$id]);
        $request->session()->put(self::SESSION, $all);

        if (!$pending || $pending['user'] !== $user->id || $pending['expires'] < time() || !Settings::enabled()) {
            return $this->problem('This request expired. Start the connection again from your AI client.');
        }

        $back = function (array $params) use ($pending) {
            $query = http_build_query(array_filter($params + ['state' => $pending['state'], 'iss' => Urls::issuer()], fn ($v) => $v !== null), '', '&', PHP_QUERY_RFC3986);

            return redirect()->away($pending['redirect_uri'] . (str_contains($pending['redirect_uri'], '?') ? '&' : '?') . $query);
        };

        // Only what the form could offer to this user survives.
        $servers = $request->boolean('all_servers')
            ? [Grant::ALL_SERVERS]
            : $user->accessibleServers()->whereIn('servers.uuid', array_filter((array) $request->input('servers'), 'is_string'))->pluck('uuid')->all();
        $offered = collect($this->groups())->flatMap(fn ($group) => array_keys($group['actions']))->all();
        $actions = array_values(array_intersect($offered, (array) $request->input('actions')));

        if ($request->input('decision') !== 'allow' || !$actions) {
            return $back(['error' => 'access_denied']);
        }

        $code = Str::random(64);
        Cache::put('mcp-bridge:code:' . Grant::hash($code), [
            'user' => $user->id, 'client' => $pending['client'], 'redirect_uri' => $pending['redirect_uri'],
            'challenge' => $pending['challenge'], 'servers' => $servers, 'actions' => $actions,
        ], now()->addMinutes(2));

        return $back(['code' => $code]);
    }

    /**
     * What can be granted now: installed adapters; writes only if the administrator enabled them.
     *
     * @return array<string, array{label: string, actions: array<string, array{description: string, write: bool}>}>
     */
    private function groups(): array
    {
        $groups = [];
        foreach ($this->gateway->mcpAdapters() as $adapter) {
            $status = $adapter->status();
            $actions = [];
            foreach (in_array($status, ['ready', 'untested'], true) ? $adapter->actions() : [] as $name => $action) {
                $write = $action['write'] ?? false;
                if ($write ? $status === 'ready' && Policy::allows("{$adapter->id}.$name") : Policy::allowsRead("{$adapter->id}.$name")) {
                    $actions[$action['group'] ?? $adapter->label()]["{$adapter->id}.$name"] = ['description' => $action['description'], 'write' => $write];
                }
            }
            foreach ($actions as $label => $set) {
                $groups["{$adapter->id}:$label"] = ['label' => $label, 'actions' => $set];
            }
        }

        return $groups;
    }

    private function problem(string $message): Response
    {
        return $this->page('mcp-bridge::consent', ['problem' => $message], 400);
    }

    /** @param  array<string, mixed>  $data */
    private function page(string $view, array $data, int $status = 200): Response
    {
        return new Response(view($view, $data)->render(), $status, [
            'Content-Security-Policy' => "frame-ancestors 'none'",
            'X-Frame-Options' => 'DENY',
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
