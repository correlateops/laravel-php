<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Notifications;

use CorrelateOps\LaravelPhp\Alerts\MonitorRule;
use Illuminate\Contracts\Config\Repository;

/** @internal Host-owned destinations. Only channel names and hashes enter storage. */
final readonly class ChannelDestination
{
    private const ADDRESS_KEYS = ['email' => 'email', 'slack' => 'slack_url', 'discord' => 'discord_url'];

    private function __construct(public string $channel, public string $address, public ?string $chat = null) {}

    public static function configured(Repository $config, string $channel): self|WebhookDestination|null
    {
        if ($config->get('correlateops.driver') !== 'local') {
            return null;
        }
        if ($channel === 'webhook') {
            return WebhookDestination::configured($config, strict: false);
        }
        if ($channel === 'telegram') {
            if (self::invalidTelegramSettings($config)) {
                return null;
            }
            $token = $config->get('correlateops.alert_telegram_token');
            $chat = $config->get('correlateops.alert_telegram_chat_id');

            return new self($channel, "https://api.telegram.org/bot{$token}/sendMessage", (string) $chat);
        }
        $key = self::ADDRESS_KEYS[$channel] ?? null;
        $address = $key ? $config->get('correlateops.alert_'.$key) : null;
        if (! is_string($address) || strlen($address) > 2048) {
            return null;
        }
        $valid = match ($channel) {
            'email' => filter_var($address, FILTER_VALIDATE_EMAIL),
            'slack' => preg_match('~\Ahttps://hooks\.slack\.com/services/[\w-]+/[\w-]+/[\w-]+\z~', $address),
            'discord' => preg_match('~\Ahttps://discord\.com/api/webhooks/\d+/[\w-]+\z~', $address),
        };

        return $valid ? new self($channel, $address) : null;
    }

    /** @return list<string> */
    private static function invalidTelegramSettings(Repository $config): array
    {
        $invalid = [];
        $token = $config->get('correlateops.alert_telegram_token');
        $chat = $config->get('correlateops.alert_telegram_chat_id');
        if (! is_string($token) || strlen($token) > 2048 || ! preg_match('/\A\d+:[a-zA-Z0-9_-]+\z/', $token)) {
            $invalid[] = 'telegram_token';
        }
        if ((! is_string($chat) && ! is_int($chat)) || ! preg_match('/\A(?:-?\d{1,20}|@[a-zA-Z0-9_]{5,32})\z/', (string) $chat)) {
            $invalid[] = 'telegram_chat_id';
        }

        return $invalid;
    }

    /** @return array<string, array<string, string>> Only public variable names and actions may reach the form. */
    public static function setupHints(Repository $config): array
    {
        $hints = [];
        foreach (array_keys(MonitorRule::CHANNELS) as $channel) {
            $invalid = match ($channel) {
                'telegram' => self::invalidTelegramSettings($config),
                'webhook' => WebhookDestination::invalidSettings($config),
                default => self::configured($config, $channel) ? [] : [self::ADDRESS_KEYS[$channel]],
            };
            foreach ($invalid as $key) {
                $value = $config->get('correlateops.alert_'.$key);
                $hints[$channel]['CORRELATEOPS_ALERT_'.strtoupper($key)] = match (true) {
                    $key === 'webhook_enabled' => 'Enable',
                    $value === null || (is_string($value) && trim($value) === '') => 'Set',
                    default => 'Check',
                };
            }
        }

        return $hints;
    }

    /** @return list<string> Advisory only. The host can register its own mail transport. */
    public static function emailWarnings(Repository $config): array
    {
        $warnings = [];
        $name = $config->get('mail.default');
        $mailers = $config->get('mail.mailers');
        $mailer = is_string($name) && is_array($mailers) ? ($mailers[$name] ?? null) : null;
        $transport = is_array($mailer) ? ($mailer['transport'] ?? null) : null;
        if (in_array($transport, ['log', 'array'], true)) {
            $warnings[] = "The {$transport} mailer does not deliver to an inbox. Check MAIL_MAILER.";
        } elseif (! is_string($transport) || $transport === '') {
            $warnings[] = 'Check MAIL_MAILER and the default transport in config/mail.php.';
        } elseif ($transport === 'smtp') {
            $timeout = $mailer['timeout'] ?? null;
            $lease = NotificationOutbox::LEASE;
            if (! is_numeric($timeout) || ! is_finite((float) $timeout) || $timeout <= 0 || $timeout >= $lease) {
                $warnings[] = "Set a positive SMTP timeout well below the {$lease}-second sender lease in config/mail.php.";
            }
        }
        $from = $config->get('mail.from.address');
        if (! is_string($from) || ! filter_var($from, FILTER_VALIDATE_EMAIL)) {
            $warnings[] = 'Check MAIL_FROM_ADDRESS for a valid default sender.';
        }

        return $warnings;
    }

    /** @return list<string> */
    public static function available(Repository $config): array
    {
        return array_values(array_filter(array_keys(MonitorRule::CHANNELS),
            static fn (string $channel) => self::configured($config, $channel) !== null));
    }

    public function fingerprint(): string
    {
        return hash('sha256', $this->address."\0".$this->chat);
    }
}
