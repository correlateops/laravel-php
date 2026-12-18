<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Installation;

use CorrelateOps\LaravelPhp\Dashboard\DashboardAccess;
use CorrelateOps\LaravelPhp\Dashboard\DashboardRouteCheck;
use CorrelateOps\LaravelPhp\DeliveryQueue;
use Illuminate\Contracts\Foundation\Application;
use Throwable;

/** @internal Check the host prerequisites without logging in, starting a session or acquiring locks. */
final readonly class DashboardChecks
{
    public function __construct(private Application $app) {}

    public function inspect(DiagnosticReport $report): void
    {
        $config = $this->app['config'];
        if ($config->get('correlateops.dashboard_enabled') !== true) {
            $report->add('dashboard', 'Dashboard', 'disabled', 'Dashboard routes are disabled.', required: false);

            return;
        }
        if ($report->dashboard === null) {
            $report->add('dashboard', 'Dashboard', 'unavailable', 'Invalid dashboard path.', 'Set CORRELATEOPS_DASHBOARD_PATH to a relative path such as internal/ops.');

            return;
        }
        $report->add('dashboard', 'Dashboard', 'ready', $report->dashboard);
        $key = $this->app->make(DeliveryQueue::class)->encryptionError() === null;
        $report->add('key', 'Encryption', $key ? 'ready' : 'unavailable', $key ? 'Application key loaded.' : 'Invalid application key.',
            $key ? '' : 'Configure APP_KEY for encrypted sessions.');
        $guard = DashboardAccess::hasIndependentGuard($config);
        $report->add('guard', 'Dashboard guard', $guard ? 'ready' : 'unavailable', $guard ? 'Independent administrator login.' : 'Guard or provider conflict.',
            $guard ? '' : 'Reserve the correlateops guard and provider for the package.');
        $problem = DashboardRouteCheck::problem($this->app, $report->dashboard);
        $report->add('routes', 'Dashboard routes', $problem === null ? 'ready' : 'unavailable', $problem ?? 'All dashboard routes registered.',
            $problem === null ? '' : 'Check CORRELATEOPS_DASHBOARD_PATH and route conflicts. If cached, run php artisan route:cache.');

        $sessions = $this->sessionStatus();
        $report->add('sessions', 'Sessions', $sessions, $sessions === 'unavailable' ? 'Session storage unavailable.' : 'Session storage configured.',
            $sessions === 'unavailable' ? 'Check SESSION_DRIVER and the host session table or directory.' : '');
        $cache = $this->cacheStatus($config->get('cache.limiter') ?? $config->get('cache.default'));
        $report->add('cache', 'Login cache', $cache, $cache === 'unavailable' ? 'Throttle cache unavailable.' : 'Login throttling configured.',
            $cache === 'unavailable' ? 'Check the Laravel cache store and its table or directory.' : '');

        try {
            $admin = $report->connection !== null && $this->app['db']->connection($report->connection)
                ->table('correlateops_dashboard_admins')->useWritePdo()->exists();
        } catch (Throwable) {
            $admin = false;
        }
        $report->add('admin', 'Administrator', $admin ? 'ready' : 'unavailable', $admin ? 'A dashboard administrator exists.' : 'No accessible administrator.',
            $admin ? '' : 'After installation run php artisan correlateops:admin.');
    }

    private function sessionStatus(): string
    {
        $session = $this->app['config']->get('session');
        $driver = $session['driver'] ?? null;
        if ($driver === 'cookie') {
            return 'configured';
        }
        if (in_array($driver, ['redis', 'memcached', 'dynamodb', 'apc'], true)) {
            return $this->cacheStatus(($session['store'] ?? null) ?: $driver);
        }
        if (! in_array($driver, ['database', 'file', 'native'], true)) {
            return 'unavailable';
        }
        $columns = ['id', 'payload', 'last_activity', 'user_id', 'user_agent', 'ip_address'];

        return $this->usable($session, 'files', $columns) ? 'ready' : 'unavailable';
    }

    /** Validate local prerequisites without connecting to a network cache. */
    public function cacheStatus(mixed $name, bool $locks = false): string
    {
        $store = is_string($name) ? ($this->app['config']->get('cache.stores', [])[$name] ?? null) : null;
        $driver = $store['driver'] ?? null;
        if (! is_string($driver) || in_array($driver, ['', 'array', 'null'], true)) {
            return 'unavailable';
        }
        if (! in_array($driver, ['database', 'file'], true)) {
            return 'configured';
        }
        if (! $this->usable($store, 'path', ['key', 'value', 'expiration'])) {
            return 'unavailable';
        }
        if ($locks && $driver === 'database') {
            $lock = ['driver' => 'database', 'connection' => $store['lock_connection'] ?? $store['connection'] ?? null,
                'table' => $store['lock_table'] ?? 'cache_locks'];

            return $this->usable($lock, 'path', ['key', 'owner', 'expiration']) ? 'ready' : 'unavailable';
        }

        return 'ready';
    }

    private function usable(array $settings, string $pathKey, array $columns): bool
    {
        $driver = $settings['driver'] ?? null;
        if ($driver === 'database') {
            try {
                $connection = $this->app['db']->connection($settings['connection'] ?? null);

                return $connection->getSchemaBuilder()->hasColumns($settings['table'], $columns);
            } catch (Throwable) {
                return false;
            }
        }
        $path = $settings[$pathKey] ?? null;

        return is_string($path) && is_dir($path) && is_readable($path) && is_writable($path);
    }
}
