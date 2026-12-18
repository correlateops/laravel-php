<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use Illuminate\Auth\SessionGuard;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/** @internal */
final readonly class SessionController
{
    public function __construct(private Factory $auth) {}

    public function login(): Response
    {
        return response()->view('correlateops::login');
    }

    public function authenticate(Request $request, RateLimiter $limiter): Response|RedirectResponse
    {
        /** @var SessionGuard $guard */
        $guard = $this->auth->guard('correlateops');
        $key = 'correlateops:login:'.hash('sha256', (string) $request->ip());
        $email = DashboardAdmin::normalizeEmail($request->post('email'));
        $password = $request->post('password');
        try {
            if ($limiter->tooManyAttempts($key, 5)) {
                $seconds = $limiter->availableIn($key);

                return response()->view('correlateops::login', [
                    'error' => "Too many attempts. Try again in {$seconds} seconds.",
                ], 429, ['Retry-After' => $seconds]);
            }
            $limiter->hit($key, 60);
            if ($email === null || ! DashboardAdmin::validPassword($password)
                || ! $guard->attempt(compact('email', 'password'))) {
                return response()->view('correlateops::login', [
                    'error' => 'The email or password is incorrect.', 'email' => $email,
                ], 422);
            }
            $request->session()->put(DashboardAccess::SIGNATURE, $guard->user()->sessionSignature());
            $limiter->clear($key);
        } catch (Throwable) {
            // Laravel writes the guard key before dispatching the host's login listeners.
            DashboardAccess::forget($request, $guard);

            return response()->view('correlateops::login', [
                'error' => 'Dashboard sign-in is unavailable. Try again later.',
            ], 503);
        }

        $request->session()->regenerateToken();
        $route = $request->session()->pull('correlateops.intended', 'correlateops.dashboard.overview');

        $parameters = $request->session()->pull('correlateops.parameters', []);
        $target = is_array($parameters) ? DashboardLocation::destination($route, $parameters, $parameters) : null;
        if ($event = DashboardLocation::eventLogin($request->query())) {
            $target = ['correlateops.dashboard.events', $event];
        }

        return $target && app('router')->has($target[0])
            ? redirect()->route($target[0], $target[1])
            : redirect()->route('correlateops.dashboard.overview');
    }

    public function logout(Request $request): RedirectResponse
    {
        /** @var SessionGuard $guard */
        $guard = $this->auth->guard('correlateops');
        $guard->logout();
        DashboardAccess::forget($request, $guard);
        $request->session()->regenerate(true);

        return redirect()->route('correlateops.dashboard.login');
    }
}
