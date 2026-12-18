<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/** @internal Keep all questions on the calling command's input stream. */
final class AdminPrompt
{
    public static function create(Command $command, mixed $address = null): int
    {
        $email = DashboardAdmin::normalizeEmail($address ?? $command->ask('Admin email'));
        if ($email === null) {
            $command->error('Enter a valid email address.');

            return Command::FAILURE;
        }
        if (DashboardAdmin::query()->useWritePdo()->where('email', $email)->exists()) {
            $command->error('This dashboard admin already exists.');

            return Command::FAILURE;
        }

        $hash = self::passwordHash($command);
        if ($hash === null) {
            return Command::FAILURE;
        }

        $admin = new DashboardAdmin;
        $admin->email = $email;
        $admin->password = $hash;
        if (! $admin->saveOrFail()) {
            $command->error('Could not create the dashboard admin.');

            return Command::FAILURE;
        }
        $command->getLaravel()->make(RecentChanges::class)->record('admin.create', null, (int) $admin->getKey());
        $command->info('Dashboard admin created.');

        return Command::SUCCESS;
    }

    public static function passwordHash(Command $command): ?string
    {
        $password = $command->secret('Password (at least 12 characters, at most 72 bytes)', false);
        if (! DashboardAdmin::validPassword($password) || $password !== $command->secret('Confirm password', false)) {
            $command->error('The password is invalid or the confirmation does not match.');

            return null;
        }

        return Hash::make($password);
    }
}
