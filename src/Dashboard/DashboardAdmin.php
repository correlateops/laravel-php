<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use Illuminate\Auth\Authenticatable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;

/** @internal */
final class DashboardAdmin extends Model implements AuthenticatableContract
{
    use Authenticatable;

    protected $table = 'correlateops_dashboard_admins';

    protected $hidden = ['password'];

    /** A replica may still accept the old password or return a revoked account. */
    protected function newBaseQueryBuilder(): Builder
    {
        return parent::newBaseQueryBuilder()->useWritePdo();
    }

    /** A login rehash and a CLI rotation must both replace only the password they read. */
    protected function performUpdate(EloquentBuilder $query): bool
    {
        if (! $this->isDirty('password')) {
            return parent::performUpdate($query);
        }

        // Prompting, verification and password hashing finish before taking the row lock.
        return $this->getConnection()->transaction(function () use ($query): bool {
            $current = $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->first();
            if (! $current || $current->email !== $this->getRawOriginal('email')
                || ! hash_equals($current->getAuthPassword(), $this->getRawOriginal('password'))) {
                // Laravel's rehash provider ignores a false save result and would sign in a stale user.
                throw new AuthenticationException;
            }

            return parent::performUpdate($query);
        });
    }

    public function sessionSignature(): string
    {
        return hash_hmac('sha256', 'correlateops.admin|'.$this->getAuthIdentifier().'|'.$this->getAuthPassword(), app('encrypter')->getKey());
    }

    public function getConnectionName(): ?string
    {
        return config('correlateops.connection');
    }

    public static function normalizeEmail(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 254 || ! filter_var(trim($value), FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return strtolower(trim($value));
    }

    public static function validPassword(mixed $password): bool
    {
        // Keep the entire password within bcrypt's byte limit.
        return is_string($password) && strlen($password) <= 72 && mb_strlen($password) >= 12
            && ! str_contains($password, "\0");
    }
}
