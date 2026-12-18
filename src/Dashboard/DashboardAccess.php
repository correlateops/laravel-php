<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** @internal */
final readonly class DashboardAccess
{
    public const SIGNATURE = 'correlateops.admin_signature';

    private const GUARD = ['driver' => 'session', 'provider' => 'correlateops'];

    private const PROVIDER = ['driver' => 'eloquent', 'model' => DashboardAdmin::class];

    public function __construct(private Repository $config, private Factory $auth) {}

    public static function registerGuard(Repository $config): void
    {
        if (! $config->has('auth.guards.correlateops') && ! $config->has('auth.providers.correlateops')) {
            $config->set('auth.guards.correlateops', self::GUARD);
            $config->set('auth.providers.correlateops', self::PROVIDER);
        }
    }

    public static function hasIndependentGuard(Repository $config): bool
    {
        return $config->get('auth.guards.correlateops') === self::GUARD
            && $config->get('auth.providers.correlateops') === self::PROVIDER
            && $config->get('auth.defaults.guard') !== 'correlateops';
    }

    public static function path(Repository $config): ?string
    {
        $path = $config->get('correlateops.dashboard_path');
        if ($config->get('correlateops.driver') !== 'local'
            || $config->get('correlateops.dashboard_enabled') !== true
            || ! is_string($path) || strlen($path) > 120
            || ! preg_match('~\A[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*\z~', $path)) {
            return null;
        }

        return $path;
    }

    public function handle(Request $request, Closure $next): Response
    {
        // Cached routes may outlive the configuration that registered them.
        $path = self::path($this->config);
        if ($path === null || $request->route()->getPrefix() !== $path) {
            $response = new Response('Not found', 404);
        } elseif ($request->routeIs('correlateops.dashboard.asset') && $request->route('asset') === 'dashboard.css') {
            $response = $next($request);
        } else {
            $response = $this->authorize($request) ?? $next($request);
        }

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");

        return $response;
    }

    private function authorize(Request $request): ?Response
    {
        // Never accept credentials through a similarly named host guard or provider.
        if (! self::hasIndependentGuard($this->config)) {
            return new Response('Dashboard authentication is unavailable.', 503);
        }

        try {
            /** @var SessionGuard $guard */
            $guard = $this->auth->guard('correlateops');
            $admin = $guard->user();
            $signature = $request->session()->get(self::SIGNATURE);
            $signedIn = $admin instanceof DashboardAdmin && is_string($signature)
                && hash_equals($admin->sessionSignature(), $signature);
            if (! $signedIn && ($admin || $signature !== null || $request->session()->has($guard->getName()))) {
                self::forget($request, $guard);
            }
        } catch (Throwable) {
            return new Response('Dashboard authentication is unavailable.', 503);
        }

        if ($request->routeIs('correlateops.dashboard.login', 'correlateops.dashboard.authenticate')) {
            if ($signedIn && ($event = DashboardLocation::eventLogin($request->query())) && app('router')->has('correlateops.dashboard.events')) {
                return redirect()->route('correlateops.dashboard.events', $event);
            }

            return $signedIn ? redirect()->route('correlateops.dashboard.overview') : null;
        }
        if ($signedIn) {
            return null;
        }

        $route = $request->route();
        $target = DashboardLocation::destination($route->getName(), $route->parameters(), DashboardLocation::requestQuery($request));
        if ($target && isset($target[1]['event'])) {
            // Each investigation carries its own destination through sign-in.
            return redirect()->route('correlateops.dashboard.login', $target[1]);
        }
        if ($target !== null) {
            $request->session()->put('correlateops.intended', $target[0]);
            $request->session()->put('correlateops.parameters', $target[1]);
        }

        return redirect()->route('correlateops.dashboard.login');
    }

    public static function forget(Request $request, SessionGuard $guard): void
    {
        // Both guards share one underlying session. Keep all host authentication and CSRF state.
        $request->session()->forget([$guard->getName(), 'password_hash_correlateops', self::SIGNATURE]);
        $guard->forgetUser();
    }
}
