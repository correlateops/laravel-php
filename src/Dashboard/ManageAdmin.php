<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\EventDelivery;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

/** @internal */
final class ManageAdmin extends Command
{
    protected $signature = 'correlateops:admin {email?}
        {--rotate-password : Change a password and expire existing dashboard logins}
        {--revoke : Remove an existing dashboard admin}';

    protected $description = 'Create a dashboard admin, rotate a password or revoke access';

    public function handle(EventDelivery $delivery): int
    {
        try {
            return $delivery->withoutReporting(function (): int {
                $rotate = $this->option('rotate-password');
                $revoke = $this->option('revoke');
                if ($rotate && $revoke) {
                    $this->error('Choose either --rotate-password or --revoke.');

                    return self::FAILURE;
                }
                if (! $rotate && ! $revoke) {
                    return AdminPrompt::create($this, $this->argument('email'));
                }
                $email = DashboardAdmin::normalizeEmail($this->argument('email') ?? $this->ask('Admin email'));
                if ($email === null) {
                    $this->error('Enter a valid email address.');

                    return self::FAILURE;
                }

                $admin = DashboardAdmin::query()->where('email', $email)->first();
                if (! $admin) {
                    $this->error('Dashboard admin not found.');

                    return self::FAILURE;
                }

                $result = $rotate ? $this->rotate($admin) : $this->revoke($admin);
                if ($result === self::SUCCESS) {
                    $this->getLaravel()->make(RecentChanges::class)
                        ->record($rotate ? 'admin.rotate' : 'admin.revoke', null, (int) $admin->getKey());
                }

                return $result;
            });
        } catch (UniqueConstraintViolationException) {
            $this->error('This dashboard admin already exists.');
        } catch (Throwable) {
            $this->error('Could not manage dashboard admins. Check the dashboard migration and connection.');
        }

        return self::FAILURE;
    }

    private function rotate(DashboardAdmin $admin): int
    {
        $this->line('Existing dashboard logins for this admin will expire on their next request.');
        $hash = AdminPrompt::passwordHash($this);
        if ($hash === null) {
            return self::FAILURE;
        }

        $admin->password = $hash;
        try {
            $saved = $admin->save();
        } catch (AuthenticationException) {
            $saved = false;
        }
        if (! $saved) {
            $this->error('This dashboard admin changed. Check the account and try again.');

            return self::FAILURE;
        }
        $this->info('Dashboard password changed. The administrator retains the same ID and history.');

        return self::SUCCESS;
    }

    private function revoke(DashboardAdmin $admin): int
    {
        if (! DashboardAdmin::query()->whereKeyNot($admin->getKey())->exists()) {
            $this->warn('This is the last dashboard admin. Create another admin from the CLI to restore access.');
        }
        if (! $this->confirm("Revoke dashboard access for {$admin->email}?")) {
            return self::FAILURE;
        }
        if (! DashboardAdmin::query()->whereKey($admin->getKey())->where('email', $admin->email)->delete()) {
            $this->error('Dashboard admin not found.');

            return self::FAILURE;
        }
        $this->info('Dashboard admin revoked.');

        return self::SUCCESS;
    }
}
