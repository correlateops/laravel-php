<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Throwable;

/** @internal Compare package declarations without dispatching a request on the host. */
final class DashboardRouteCheck
{
    public static function settingsAvailable(): bool
    {
        return self::problem(app(), config('correlateops.dashboard_path'), settingsOnly: true) === null;
    }

    public static function problem(Application $app, string $dashboard, bool $settingsOnly = false): ?string
    {
        try {
            // Use a separate router even when the host loaded its routes from cache.
            $expected = new Router(new Dispatcher);
            DashboardRoutes::register($expected, ltrim($dashboard, '/'), $settingsOnly);
            $routes = $app['router']->getRoutes();
            $byMethod = [];
            foreach ($expected->getRoutes() as $definition) {
                $name = $definition->getName();
                $route = $routes->getByName($name);
                if (! $route) {
                    return 'Missing route '.$name.'.';
                }
                if (! self::matches($definition, $route)) {
                    return 'Route mismatch for '.$name.'.';
                }
                // In the uncached collection a later multi-method route can take over
                // a URI while leaving the original named route intact.
                if ($routes instanceof RouteCollection) {
                    foreach ($route->methods() as $method) {
                        $byMethod[$method] ??= $routes->get($method);
                        if (($byMethod[$method][$route->getDomain().$route->uri()] ?? null) !== $route) {
                            return 'Route conflict for '.$name.'.';
                        }
                    }
                }
            }
        } catch (Throwable) {
            return 'Could not inspect dashboard routes.';
        }

        return null;
    }

    private static function matches(Route $expected, Route $route): bool
    {
        if ($route->getName() !== $expected->getName() || $route->uri() !== $expected->uri()
            || $route->getPrefix() !== $expected->getPrefix() || $route->getDomain() !== $expected->getDomain()
            || $route->methods() !== $expected->methods()
            || $route->getActionName() !== $expected->getActionName() || $route->getAction('uses') !== $expected->getAction('uses')) {
            return false;
        }
        foreach ($expected->wheres as $parameter => $pattern) {
            if (($route->wheres[$parameter] ?? null) !== $pattern) {
                return false;
            }
        }

        // Check the declarations in order without resolving host middleware or controllers.
        $position = -1;
        foreach ($expected->middleware() as $middleware) {
            $index = array_search($middleware, $route->middleware(), true);
            if ($index === false || $index <= $position || in_array($middleware, (array) $route->getAction('excluded_middleware'), true)) {
                return false;
            }
            $position = $index;
        }

        return true;
    }
}
