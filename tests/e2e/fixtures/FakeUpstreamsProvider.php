<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Message\RequestInterface;

/** TEST PANEL ONLY: sends Modrinth and Cloudflare calls to the local fakes. */
class FakeUpstreamsProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Lets the tests open a browser session without driving the Livewire login form.
        Route::middleware('web')->get('/__test/login/{name}', function (string $name) {
            Auth::login(User::where('username', $name)->firstOrFail());
            request()->session()->regenerate();

            return 'ok';
        });

        Http::globalRequestMiddleware(function (RequestInterface $request) {
            $host = $request->getUri()->getHost();
            $prefix = ['api.modrinth.com' => '/modrinth', 'api.cloudflare.com' => '/cloudflare'][$host] ?? null;
            if ($prefix === null) {
                return $request;
            }
            $uri = $request->getUri()->withScheme('http')->withHost('127.0.0.1')->withPort((int) env('FAKE_PORT', 8390))->withPath($prefix . $request->getUri()->getPath());

            return $request->withUri($uri);
        });
    }
}
