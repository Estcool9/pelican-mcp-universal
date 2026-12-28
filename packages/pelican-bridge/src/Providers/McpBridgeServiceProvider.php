<?php

namespace Estcool9\McpBridge\Providers;

use App\Http\Middleware\Activity\ServerSubject;
use App\Http\Middleware\Api\Client\Server\AuthenticateServerAccess;
use App\Http\Middleware\Api\Client\Server\ResourceBelongsToServer;
use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Http\Middleware\TrackUserSession;
use App\Models\User;
use Estcool9\McpBridge\Http\ApprovalPageController;
use Estcool9\McpBridge\Http\BridgeController;
use Estcool9\McpBridge\Http\Middleware\AuthenticateAgent;
use Estcool9\McpBridge\Mcp\McpController;
use Estcool9\McpBridge\Models\Grant;
use Estcool9\McpBridge\OAuth\ConsentController;
use Estcool9\McpBridge\OAuth\OAuthController;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class McpBridgeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // A password change ends every connected app of that account.
        User::updated(function (User $user) {
            if ($user->wasChanged('password')) {
                Grant::where('user_id', $user->id)->delete();
            }
        });

        foreach (['mcp' => 240, 'oauth' => 60, 'register' => 10] as $name => $perMinute) {
            RateLimiter::for("mcp-bridge-$name", fn (Request $request) => Limit::perMinute($perMinute)->by($request->bearerToken() ? hash('sha256', $request->bearerToken()) : $request->ip()));
        }

        if ($this->app->routesAreCached()) {
            return;
        }

        // Same middleware stack as the Panel's own client API.
        Route::middleware(['api', 'client-api', 'throttle:api.client'])
            ->prefix('api/client/mcp-bridge')
            ->group(function () {
                Route::get('/', [BridgeController::class, 'capabilities']);
                Route::post('/run', [BridgeController::class, 'run']);
                Route::post('/approvals', [BridgeController::class, 'requestApproval']);
                Route::get('/approvals/{approval}', [BridgeController::class, 'approval']);
                Route::post('/approvals/{approval}/consume', [BridgeController::class, 'consume']);

                Route::prefix('servers/{server:uuid}')
                    ->middleware([ServerSubject::class, AuthenticateServerAccess::class, ResourceBelongsToServer::class])
                    ->group(function () {
                        Route::get('/', [BridgeController::class, 'serverCapabilities']);
                        Route::post('/run', [BridgeController::class, 'serverRun']);
                    });
            });

        // Paired agents: plugin actions only. No core approvals and no Panel API behind this credential.
        Route::middleware([SubstituteBindings::class, AuthenticateAgent::class, 'throttle:api.client'])
            ->prefix('api/mcp-bridge')
            ->group(function () {
                Route::get('/', [BridgeController::class, 'capabilities']);
                Route::get('/servers', [BridgeController::class, 'servers']);
                Route::post('/run', [BridgeController::class, 'run']);

                Route::prefix('servers/{server:uuid}')
                    ->middleware([ServerSubject::class, AuthenticateServerAccess::class, ResourceBelongsToServer::class])
                    ->group(function () {
                        Route::get('/', [BridgeController::class, 'serverCapabilities']);
                        Route::post('/run', [BridgeController::class, 'serverRun']);
                    });
            });

        // The MCP endpoint and OAuth: no session and no cookie, every credential is in the request.
        Route::middleware('throttle:mcp-bridge-mcp')->group(function () {
            // Not /mcp: that address is left to the Panel's own MCP server.
            Route::post('mcp-bridge/mcp', McpController::class);
            // Stateless server: no event stream to open, no session to end.
            Route::match(['get', 'delete'], 'mcp-bridge/mcp', fn () => response('', 405, ['Allow' => 'POST']));
        });
        Route::middleware('throttle:mcp-bridge-oauth')->group(function () {
            Route::get('.well-known/oauth-protected-resource/mcp-bridge/mcp', [OAuthController::class, 'resource']);
            // RFC 8414 and the OpenID form clients also try, for an issuer with a path.
            Route::get('.well-known/oauth-authorization-server/mcp-bridge', [OAuthController::class, 'server']);
            Route::get('.well-known/openid-configuration/mcp-bridge', [OAuthController::class, 'server']);
            Route::get('mcp-bridge/.well-known/openid-configuration', [OAuthController::class, 'server']);
            Route::post('mcp-bridge/token', [OAuthController::class, 'token']);
            Route::post('mcp-bridge/revoke', [OAuthController::class, 'revoke']);
        });
        Route::post('mcp-bridge/register', [OAuthController::class, 'register'])->middleware('throttle:mcp-bridge-register');

        // Consent: the Panel's own login, including its revoked devices check.
        // rc.4 has no device revocation to check.
        $devices = class_exists(TrackUserSession::class) ? [TrackUserSession::class . ':web'] : [];
        // The Panel's own two-factor requirement applies too.
        Route::middleware(['web', 'auth.session', 'auth', ...$devices, RequireTwoFactorAuthentication::class, 'throttle:mcp-bridge-oauth'])->group(function () {
            Route::get('mcp-bridge/authorize', [ConsentController::class, 'show']);
            Route::post('mcp-bridge/authorize', [ConsentController::class, 'decide']);
        });

        // Approval happens in a logged in browser session only: an API key cannot reach these routes.
        Route::middleware(['web', 'auth.session', 'auth'])
            ->prefix('mcp-bridge')
            ->group(function () {
                Route::get('/approvals', [ApprovalPageController::class, 'index'])->name('mcp-bridge.approvals');
                Route::post('/approvals/{approval}', [ApprovalPageController::class, 'decide'])->name('mcp-bridge.decide');
            });
    }
}
