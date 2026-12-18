<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Notifications;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

/** @internal */
final readonly class WebhookDestination
{
    private function __construct(public string $url, private string $secret) {}

    public static function enabled(Repository $config): bool
    {
        return $config->get('correlateops.driver') === 'local' && $config->get('correlateops.alert_webhook_enabled') === true;
    }

    /** A channel lookup treats invalid settings as unavailable. Configuration read errors always propagate. */
    public static function configured(Repository $config, bool $strict = true): ?self
    {
        if (! self::enabled($config)) {
            return null;
        }

        if (self::invalidSettings($config)) {
            return $strict ? throw new InvalidArgumentException('Invalid Alert webhook configuration.') : null;
        }

        return new self($config->get('correlateops.alert_webhook_url'), $config->get('correlateops.alert_webhook_secret'));
    }

    /** @return list<string> Setting names only, even when the webhook is disabled. */
    public static function invalidSettings(Repository $config): array
    {
        $invalid = [];
        if ($config->get('correlateops.alert_webhook_enabled') !== true) {
            $invalid[] = 'webhook_enabled';
        }
        $url = $config->get('correlateops.alert_webhook_url');
        if (! is_string($url) || strlen($url) > 2048 || ! filter_var($url, FILTER_VALIDATE_URL)
            || ! preg_match('~\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]+)?(?:/[a-zA-Z0-9._/-]*)?\z~', $url)) {
            $invalid[] = 'webhook_url';
        }
        $secret = $config->get('correlateops.alert_webhook_secret');
        if (! is_string($secret) || strlen(trim($secret)) < 32 || strlen($secret) > 512) {
            $invalid[] = 'webhook_secret';
        }

        return $invalid;
    }

    /** @return list<string> Public variable names only. */
    public static function invalidVariables(Repository $config): array
    {
        return array_map(static fn (string $key): string => 'CORRELATEOPS_ALERT_'.strtoupper($key), self::invalidSettings($config));
    }

    public function fingerprint(): string
    {
        return hash('sha256', $this->url);
    }

    public function signature(string $timestamp, string $body): string
    {
        return 'v1='.hash_hmac('sha256', $timestamp.'.'.$body, $this->secret);
    }
}
