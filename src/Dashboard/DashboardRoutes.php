<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use Illuminate\Routing\Router;

/** @internal Dashboard registration, navigation and sign-in destinations. */
final class DashboardRoutes
{
    public const PREFIX = 'correlateops.dashboard.';

    /** Resumable GET pages in sidebar order. Login, assets and actions stay separate. */
    public const SCREENS = [
        'overview' => 'Overview',
        'incidents' => 'Incidents',
        'alerts' => 'Alerts',
        'alert-rules' => 'Alert rules',
        'signals' => 'Signals',
        'exceptions' => 'Exceptions',
        'slow-requests' => 'Slow HTTP requests',
        'outgoing-http' => 'Outgoing HTTP',
        'slow-queries' => 'Slow queries',
        'jobs' => 'Jobs',
        'events' => 'Events',
        'health' => 'Capture health',
        'settings' => 'Settings',
    ];

    /** @return array<string, string> */
    public static function navigation(Router $router, bool $settingsAvailable): array
    {
        $screens = self::SCREENS;
        foreach ($screens as $screen => $label) {
            if (! $router->has(self::PREFIX.$screen)) {
                unset($screens[$screen]);
            }
        }
        if (! isset($screens['alerts']) || ! $router->has(self::PREFIX.'rules.save')) {
            unset($screens['alert-rules']);
        }
        if (! $settingsAvailable) {
            unset($screens['settings']);
        }

        return $screens;
    }

    public static function register(Router $router, string $prefix, bool $settingsOnly = false): void
    {
        $router->group([
            'prefix' => $prefix,
            'middleware' => ['web', DashboardAccess::class],
            'as' => self::PREFIX,
        ], $settingsOnly ? self::settings(...) : self::all(...));
    }

    private static function settings(Router $router): void
    {
        $router->get('settings', [DashboardController::class, 'settings'])->name('settings');
        $router->post('settings', [DashboardController::class, 'saveSettings'])->name('settings.save');
    }

    private static function all(Router $router): void
    {
        $router->get('login', [SessionController::class, 'login'])->name('login');
        $router->post('login', [SessionController::class, 'authenticate'])->name('authenticate');
        $router->post('logout', [SessionController::class, 'logout'])->name('logout');
        $router->get('/', [DashboardController::class, 'overview'])->name('overview');
        $router->get('exceptions/{fingerprint?}', [DashboardController::class, 'exceptions'])
            ->where('fingerprint', 'v1:[a-f0-9]{64}')->name('exceptions');
        $router->get('slow-requests', [DashboardController::class, 'slowRequests'])->name('slow-requests');
        $router->get('outgoing-http', [DashboardController::class, 'outgoingHttp'])->name('outgoing-http');
        $router->get('jobs', [DashboardController::class, 'jobs'])->name('jobs');
        $router->get('slow-queries', [DashboardController::class, 'slowQueries'])->name('slow-queries');
        $router->get('events', [DashboardController::class, 'events'])->name('events');
        $router->get('incidents/{incidentId?}', [DashboardController::class, 'incidents'])->whereUuid('incidentId')->name('incidents');
        $router->post('alerts/{alertId}/incident', IncidentActions::class)->whereUuid('alertId')->name('declare');
        $router->post('incidents/{incidentId}/{action}', IncidentActions::class)->whereUuid('incidentId')
            ->whereIn('action', ['claim', 'release', 'acknowledge', 'investigate', 'note', 'mitigate', 'monitor', 'resolve', 'cancel', 'close'])
            ->name('incident.change');
        $router->get('alerts/{alertId?}', [DashboardController::class, 'alerts'])->whereUuid('alertId')->name('alerts');
        $router->post('alerts/{alertId}/{action}', [AlertActions::class, 'respond'])
            ->whereUuid('alertId')->whereIn('action', ['acknowledge', 'resolve'])->name('respond');
        $router->get('alert-rules', [DashboardController::class, 'rules'])->name('alert-rules');
        $router->post('alert-rules/{ruleId?}', [AlertActions::class, 'rules'])->whereUuid('ruleId')->name('rules.save');
        $router->get('signals/{signalId?}', [DashboardController::class, 'signals'])
            ->where('signalId', '[a-f0-9]{64}')->name('signals');
        self::settings($router);
        $router->get('health', [DashboardController::class, 'health'])->name('health');
        $router->get('assets/{asset}', [DashboardController::class, 'asset'])
            ->where('asset', 'dashboard[.](css|js)')->name('asset');
    }
}
