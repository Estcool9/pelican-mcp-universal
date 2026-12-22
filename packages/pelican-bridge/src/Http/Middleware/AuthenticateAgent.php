<?php

namespace Estcool9\McpBridge\Http\Middleware;

use App\Models\User;
use Closure;
use Estcool9\McpBridge\Agents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

class AuthenticateAgent
{
    public function handle(Request $request, Closure $next): mixed
    {
        $id = ($token = $request->bearerToken()) ? Agents::userIdFor($token) : null;
        $user = $id ? User::find($id) : null;
        if (!$user) {
            throw new UnauthorizedHttpException('Bearer', 'Unknown or revoked agent.');
        }

        // Only for this request: no session is created.
        Auth::setUser($user);
        $request->setUserResolver(fn () => $user);

        return $next($request);
    }
}
