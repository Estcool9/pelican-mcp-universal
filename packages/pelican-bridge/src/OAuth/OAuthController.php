<?php

namespace Estcool9\McpBridge\OAuth;

use Estcool9\McpBridge\Models\Client;
use Estcool9\McpBridge\Models\Grant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** The machine side of OAuth 2.1: discovery, client registration, tokens. Public clients with PKCE only. */
class OAuthController extends Controller
{
    private const MAX_UNUSED_CLIENTS = 200;

    public function resource(): JsonResponse
    {
        return new JsonResponse([
            'resource' => Urls::mcp(),
            'authorization_servers' => [Urls::issuer()],
            'bearer_methods_supported' => ['header'],
            'resource_name' => (string) config('app.name', 'Pelican'),
        ], 200, [], JSON_UNESCAPED_SLASHES);
    }

    public function server(): JsonResponse
    {
        $issuer = Urls::issuer();

        return new JsonResponse([
            'issuer' => $issuer,
            'authorization_endpoint' => "$issuer/authorize",
            'token_endpoint' => "$issuer/token",
            'registration_endpoint' => "$issuer/register",
            'revocation_endpoint' => "$issuer/revoke",
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'authorization_response_iss_parameter_supported' => true,
        ], 200, [], JSON_UNESCAPED_SLASHES);
    }

    /** RFC 7591. Anyone can register, which gives nothing until a signed in user consents. */
    public function register(Request $request): JsonResponse
    {
        $uris = $request->input('redirect_uris');
        if (!is_array($uris) || !$uris || count($uris) > 10 || !collect($uris)->every(fn ($u) => is_string($u) && self::allowedRedirect($u))) {
            return $this->error('invalid_redirect_uri', 'Provide 1 to 10 redirect URIs: https, loopback http, or an app scheme.');
        }

        // Registrations nobody finished make room for new ones.
        $unused = Client::query()->whereDoesntHave('grants');
        $excess = (clone $unused)->count() - self::MAX_UNUSED_CLIENTS + 1;
        if ($excess > 0) {
            Client::query()->whereKey((clone $unused)->oldest('id')->limit($excess)->pluck('id'))->delete();
        }

        $name = $request->input('client_name');
        $name = is_string($name) ? trim((string) preg_replace('/[\p{C}]+/u', '', $name)) : '';
        $client = Client::create(['client_id' => Str::random(40), 'name' => mb_substr($name ?: 'Unnamed app', 0, 100), 'redirect_uris' => array_values($uris)]);

        return new JsonResponse([
            'client_id' => $client->client_id,
            'client_id_issued_at' => $client->created_at->getTimestamp(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], 201, ['Cache-Control' => 'no-store']);
    }

    public function token(Request $request): JsonResponse
    {
        $client = Client::where('client_id', (string) $request->input('client_id'))->first();
        if (!$client) {
            return $this->error('invalid_client', 'Unknown client.', 401);
        }
        $resource = $request->input('resource');
        if ($resource !== null && !self::isResource($resource)) {
            return $this->error('invalid_target', 'The resource is not this MCP server.');
        }

        return match ($request->input('grant_type')) {
            'authorization_code' => $this->exchange($request, $client),
            'refresh_token' => $this->refresh($request, $client),
            default => $this->error('unsupported_grant_type', 'Use authorization_code or refresh_token.'),
        };
    }

    /** RFC 7009: unknown tokens are not an error. */
    public function revoke(Request $request): JsonResponse
    {
        $hash = Grant::hash((string) $request->input('token'));
        Grant::where('access_hash', $hash)->orWhere('refresh_hash', $hash)->delete();

        return new JsonResponse((object) []);
    }

    public static function allowedRedirect(string $uri): bool
    {
        if (strlen($uri) > 2000 || preg_match('/[\x00-\x20\x7f#\\\\]/', $uri)) {
            return false;
        }
        $parts = parse_url($uri);
        if ($parts === false || isset($parts['user']) || isset($parts['pass']) || empty($parts['scheme'])) {
            return false;
        }

        return match (strtolower($parts['scheme'])) {
            'https' => !empty($parts['host']),
            'http' => in_array(strtolower($parts['host'] ?? ''), ['localhost', '127.0.0.1', '[::1]'], true),
            'cursor', 'vscode', 'vscode-insiders' => true,
            // Native apps: reverse domain schemes such as com.example.app:/callback
            default => preg_match('/^[a-z][a-z0-9-]*(\.[a-z0-9-]+)+$/i', $parts['scheme']) === 1,
        };
    }

    /** Exact match, except that a loopback redirect may use any port (RFC 8252 section 7.3). */
    public static function matchesRedirect(Client $client, string $uri): bool
    {
        $strip = fn (string $u) => preg_replace('#^(http://(?:localhost|127\.0\.0\.1|\[::1\])):\d{1,5}(?=[/?]|$)#', '$1', $u);

        return self::allowedRedirect($uri) && collect($client->redirect_uris)->contains(fn ($registered) => $strip($registered) === $strip($uri));
    }

    public static function isResource(mixed $resource): bool
    {
        return is_string($resource) && in_array(rtrim($resource, '/'), [Urls::mcp(), Urls::base()], true);
    }

    private function exchange(Request $request, Client $client): JsonResponse
    {
        $code = (string) $request->input('code');
        $key = 'mcp-bridge:code:' . Grant::hash($code);

        // Taking it out of the cache under a lock makes a code single use.
        $record = Cache::lock("$key:lock", 5)->block(3, fn () => Cache::pull($key));
        $verifier = (string) $request->input('code_verifier');

        if (!is_array($record) || $record['client'] !== $client->id || $record['redirect_uri'] !== $request->input('redirect_uri')
            || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier)
            || !hash_equals($record['challenge'], rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='))) {
            return $this->error('invalid_grant', 'The code is invalid, expired or already used.');
        }

        [$columns, $response] = Grant::newTokens();
        Grant::create(['client_id' => $client->id, 'user_id' => $record['user'], 'servers' => $record['servers'], 'actions' => $record['actions']] + $columns);
        Grant::where('expires_at', '<', now())->delete();

        return $this->tokens($response);
    }

    private function refresh(Request $request, Client $client): JsonResponse
    {
        $hash = Grant::hash((string) $request->input('refresh_token'));

        // A rotated token coming back means two parties hold it: end the grant. A few seconds of
        // grace keeps a client that refreshes twice at once from losing its connection.
        $reused = Grant::where('client_id', $client->id)->where('previous_refresh_hash', $hash)->first();
        if ($reused) {
            if ($reused->updated_at->lt(now()->subSeconds(30))) {
                $reused->delete();
            }

            return $this->error('invalid_grant', 'The refresh token was already used.');
        }

        $grant = Grant::where('client_id', $client->id)->where('refresh_hash', $hash)->where('expires_at', '>', now())->first();
        if (!$grant) {
            return $this->error('invalid_grant', 'The refresh token is invalid or expired.');
        }

        [$columns, $response] = Grant::newTokens();
        // The where clause lets only one of two concurrent requests rotate.
        $rotated = Grant::whereKey($grant->id)->where('refresh_hash', $hash)->update($columns + ['previous_refresh_hash' => $hash, 'updated_at' => now()]);

        return $rotated === 1 ? $this->tokens($response) : $this->error('invalid_grant', 'The refresh token was already used.');
    }

    /** @param  array<string, mixed>  $response */
    private function tokens(array $response): JsonResponse
    {
        return new JsonResponse($response, 200, ['Cache-Control' => 'no-store']);
    }

    private function error(string $error, string $description, int $status = 400): JsonResponse
    {
        return new JsonResponse(['error' => $error, 'error_description' => $description], $status, ['Cache-Control' => 'no-store']);
    }
}
