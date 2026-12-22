<?php

namespace Estcool9\McpBridge\Providers;

use App\Http\Middleware\Activity\ServerSubject;
use App\Http\Middleware\Api\Client\Server\AuthenticateServerAccess;
use App\Http\Middleware\Api\Client\Server\ResourceBelongsToServer;
use Estcool9\McpBridge\Http\ApprovalPageController;
use Estcool9\McpBridge\Http\BridgeController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class McpBridgeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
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

        // Approval happens in a logged in browser session only: an API key cannot reach these routes.
        Route::middleware(['web', 'auth.session', 'auth'])
            ->prefix('mcp-bridge')
            ->group(function () {
                Route::get('/approvals', [ApprovalPageController::class, 'index'])->name('mcp-bridge.approvals');
                Route::post('/approvals/{approval}', [ApprovalPageController::class, 'decide'])->name('mcp-bridge.decide');
            });
    }
}
