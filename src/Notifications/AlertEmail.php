<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Notifications;

use CorrelateOps\LaravelPhp\Dashboard\DashboardAccess;
use CorrelateOps\LaravelPhp\Dashboard\DashboardTime;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** @internal */
final class AlertEmail
{
    public static function send(ChannelDestination $destination, object $message, string $label): bool
    {
        $service = preg_replace('/[^a-zA-Z0-9 ._+-]/', '-', $message->service);
        $environment = preg_replace('/[^a-zA-Z0-9._+-]/', '-', $message->environment);
        $severity = match ($message->severity) {
            'critical' => 'Critical', 'high' => 'High', default => 'Medium',
        };
        $count = (int) $message->occurrences;
        $occurrences = number_format($count).($count === 1 ? ' occurrence' : ' occurrences');
        $opened = (new DashboardTime(config('app.timezone', 'UTC')))->local($message->opened_at)
            ->format('M j, Y · H:i:s \U\T\CP');
        $id = $message->public_id;
        $link = self::link($id);
        $subject = "[CorrelateOps · {$severity}] {$label} — {$service} ({$environment})";
        $text = "CorrelateOps alert opened\n\n{$label} · {$severity}\n{$occurrences}\n\n"
            ."Service: {$service}\nEnvironment: {$environment}\nOpened: {$opened}\nAlert ID: {$id}"
            .($link ? "\n\nView alert: {$link}" : '');

        return (bool) Mail::send(
            ['html' => 'correlateops::mail.alert', 'raw' => $text],
            compact('label', 'service', 'environment', 'severity', 'occurrences', 'opened', 'id', 'link'),
            static fn ($mail) => $mail->to($destination->address)->subject($subject),
        );
    }

    private static function link(string $id): ?string
    {
        // Anchor email links to the configured site, never the incoming Host header.
        $base = config('app.url');
        $path = DashboardAccess::path(config());
        if (! $path || ! Str::isUuid($id) || ! is_string($base) || ! filter_var($base, FILTER_VALIDATE_URL)
            || ! preg_match('~\Ahttps?://[^/?#@\\\\]+(?:/[a-zA-Z0-9._-]+)*/?\z~i', $base)) {
            return null;
        }

        return rtrim($base, '/').'/'.$path.'/alerts/'.$id;
    }
}
