<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

/** @internal Screen bounded operator input. This cannot identify arbitrary secrets or personal data. */
final class OperatorText
{
    public static function safe(mixed $value, int $max, bool $multiline = false): bool
    {
        if (! is_string($value) || strlen($value) > $max * 4 || mb_strlen($value) > $max) {
            return false;
        }
        $plain = $multiline ? str_replace(["\r", "\n"], ' ', $value) : $value;

        return preg_match('/\p{C}/u', $plain) === 0 && ! self::hasCredentials($plain);
    }

    /** Call only with bounded, valid text. */
    public static function hasCredentials(string $text): bool
    {
        if (preg_match('~esc_[0-9a-f-]{36}\.|\bbearer\s+\S|-----BEGIN [A-Z ]*PRIVATE KEY-----~iu', $text)
            || preg_match('~(?:\b|_)(?:authorization|cookie|passw(?:or)?d|(?:client[_-]?)?secret|(?:api|private)[_-]?key|(?:(?:refresh|access)[_-]?)?token)\b["\']?\s*[:=]\s*\S~iu', $text)
            || preg_match('~://[^/\s@]+:[^/\s@]+@|https://(?:hooks\.slack\.com/services/|discord\.com/api/webhooks/|api\.telegram\.org/bot)\S~iu', $text)) {
            return true;
        }

        // "Basic" is an ordinary word too. Look for an encoded username/password separator.
        if (preg_match_all('~\bbasic\s+([a-z0-9+/]+=*)~i', $text, $candidates)) {
            foreach ($candidates[1] as $token) {
                if (str_contains((string) base64_decode($token, true), ':')) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Only change the dashboard projection. Never rewrite historical records during a read. */
    public static function mask(object $record, string ...$fields): void
    {
        foreach ($fields as $field) {
            if (isset($record->$field) && ! self::safe($record->$field, 500, multiline: true)) {
                $record->$field = '[removed]';
            }
        }
    }
}
