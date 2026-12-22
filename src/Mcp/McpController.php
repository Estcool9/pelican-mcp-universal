<?php

namespace Estcool9\McpBridge\Mcp;

use App\Models\Plugin;
use Estcool9\McpBridge\Models\Grant;
use Estcool9\McpBridge\OAuth\Urls;
use Estcool9\McpBridge\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;

/**
 * MCP over Streamable HTTP, one POST and one JSON answer, nothing kept between calls. Speaks the
 * stateless 2026-07-28 revision and the earlier ones that start with "initialize".
 */
class McpController extends Controller
{
    private const MODERN = '2026-07-28';

    private const LEGACY = ['2025-11-25', '2025-06-18', '2025-03-26'];

    private const META = 'io.modelcontextprotocol/';

    private const MAX_BODY = 1048576;

    public function __construct(private Tools $tools) {}

    public function __invoke(Request $request): JsonResponse|Response
    {
        // DNS rebinding protection: a browser page must be served over https or from this machine.
        $origin = $request->headers->get('Origin');
        if ($origin !== null && !preg_match('#^(https://[^/]+|http://(localhost|127\.0\.0\.1|\[::1\])(:\d+)?)$#', $origin)) {
            return $this->error(null, -32600, 'Origin not allowed.', 403);
        }
        if (!Settings::enabled()) {
            return $this->error(null, -32600, 'MCP is not enabled on this Panel.', 403);
        }

        $token = $request->bearerToken();
        $grant = $token ? Grant::with(['user', 'client'])->where('access_hash', Grant::hash($token))->where('access_expires_at', '>', now())->where('expires_at', '>', now())->first() : null;
        if (!$grant || !$grant->user) {
            return $this->unauthorized((bool) $token);
        }
        $user = $grant->user;
        // Only for this request: no session is created.
        Auth::setUser($user);
        $request->setUserResolver(fn () => $user);
        if (!$grant->last_used_at || $grant->last_used_at->lt(now()->subMinute())) {
            $grant->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        if (strlen($request->getContent()) > self::MAX_BODY) {
            return $this->error(null, -32600, 'Request body too large.', 413);
        }
        $message = json_decode($request->getContent(), true);
        if (!is_array($message) || array_is_list($message) || !is_string($method = $message['method'] ?? null)) {
            return $this->error(null, -32700, 'Send one JSON-RPC request.', 400);
        }
        if (!array_key_exists('id', $message)) {
            return new Response('', 202);
        }
        $id = $message['id'];
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        $meta = $params['_meta'] ?? [];
        $version = $meta[self::META . 'protocolVersion'] ?? null;
        $header = $request->headers->get('MCP-Protocol-Version');
        $modern = $version !== null || $header === self::MODERN;

        if ($modern) {
            $name = (string) $request->headers->get('Mcp-Name');
            if (preg_match('/^=\?base64\?(.*)\?=$/', $name, $encoded)) {
                $name = (string) base64_decode($encoded[1], true);
            }
            if ($header !== $version || $request->headers->get('Mcp-Method') !== $method || ($method === 'tools/call' && $name !== ($params['name'] ?? null))) {
                return $this->error($id, -32020, 'Header mismatch: MCP-Protocol-Version, Mcp-Method and Mcp-Name must match the body.', 400);
            }
            if ($version !== self::MODERN) {
                return $this->error($id, -32022, 'Unsupported protocol version.', 400, ['supported' => [self::MODERN, ...self::LEGACY], 'requested' => (string) $version]);
            }
        } elseif ($header !== null && !in_array($header, self::LEGACY, true)) {
            return $this->error($id, -32600, 'Unsupported protocol version.', 400);
        }

        $info = ['name' => 'pelican-mcp-bridge', 'title' => (string) config('app.name', 'Pelican'), 'version' => (string) Plugin::find('mcp-bridge')?->version];
        $instructions = 'Manage game servers on a Pelican Panel. Start with discover_capabilities; for a problem use diagnose_server, and check the result of any fix. Changes wait for the user to approve them in the Panel: give them the approval_url, then repeat the same call with approval_id. You cannot approve yourself.';
        $cache = $modern ? ['ttlMs' => 0, 'cacheScope' => 'private'] : [];

        $result = match (true) {
            $method === 'server/discover' && $modern => ['supportedVersions' => [self::MODERN], 'capabilities' => ['tools' => (object) []], 'instructions' => $instructions] + $cache,
            $method === 'initialize' && !$modern => [
                'protocolVersion' => in_array($params['protocolVersion'] ?? null, self::LEGACY, true) ? $params['protocolVersion'] : self::LEGACY[0],
                'capabilities' => ['tools' => (object) []],
                'serverInfo' => $info,
                'instructions' => $instructions,
            ],
            $method === 'ping' => [],
            $method === 'tools/list' => ['tools' => $this->tools->definitions($grant, $user)] + $cache,
            $method === 'tools/call' => is_string($params['name'] ?? null)
                ? $this->tools->call($grant, $user, $params['name'], is_array($params['arguments'] ?? null) ? $params['arguments'] : [])
                : null,
            default => false,
        };

        if ($result === false) {
            // The modern revision asks for 404, older clients read any 404 as a lost session.
            return $this->error($id, -32601, 'Method not found.', $modern ? 404 : 200);
        }
        if ($result === null) {
            return $this->error($id, -32602, 'Unknown tool.');
        }
        if ($modern) {
            $result += ['resultType' => 'complete', '_meta' => [self::META . 'serverInfo' => $info]];
        }

        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'result' => (object) $result], 200, ['Cache-Control' => 'no-store']);
    }

    private function unauthorized(bool $invalid): JsonResponse
    {
        // RFC 9728: tells an OAuth client where to start.
        $challenge = 'Bearer resource_metadata="' . Urls::resourceMetadata() . '"' . ($invalid ? ', error="invalid_token"' : '');

        return $this->error(null, -32001, 'Sign in required.', 401)->withHeaders(['WWW-Authenticate' => $challenge]);
    }

    private function error(mixed $id, int $code, string $message, int $status = 200, ?array $data = null): JsonResponse
    {
        return new JsonResponse(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message] + ($data ? ['data' => $data] : [])], $status, ['Cache-Control' => 'no-store']);
    }
}
