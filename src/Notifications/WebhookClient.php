<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Notifications;

use CorrelateOps\LaravelPhp\Alerts\MonitorRule;
use CorrelateOps\LaravelPhp\DeliveryOutcome;
use CorrelateOps\LaravelPhp\DeliveryResult;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\TransferStats;
use Throwable;

/** @internal */
final readonly class WebhookClient
{
    public function __construct(private ClientInterface $http) {}

    public function send(WebhookDestination|ChannelDestination $destination, object $message): DeliveryResult
    {
        if ($destination instanceof ChannelDestination) {
            $label = MonitorRule::LABELS[$message->monitor] ?? 'Alert';
            if ($destination->channel === 'email') {
                try {
                    $sent = AlertEmail::send($destination, $message, $label);

                    return new DeliveryResult($sent ? DeliveryOutcome::Accepted : DeliveryOutcome::Rejected);
                } catch (Throwable) {
                    return new DeliveryResult(DeliveryOutcome::TemporaryRejection);
                }
            }
            $service = preg_replace('/[^a-zA-Z0-9 ._-]/', '-', $message->service.' / '.$message->environment);
            $unit = (int) $message->occurrences === 1 ? 'occurrence' : 'occurrences';
            $text = "CorrelateOps • {$service} • {$label} • {$message->severity} • {$message->occurrences} {$unit}\nAlert {$message->public_id}";
            $payload = match ($destination->channel) {
                'discord' => ['content' => $text, 'allowed_mentions' => ['parse' => []]],
                'telegram' => ['chat_id' => $destination->chat, 'text' => $text],
                'slack' => ['text' => $text],
            };

            return $this->post($destination->address, json_encode($payload, JSON_THROW_ON_ERROR), []);
        }

        $body = json_encode([
            'type' => 'alert.opened', 'alert_id' => $message->public_id,
            'service' => $message->service, 'environment' => $message->environment,
            'severity' => $message->severity, 'occurrences' => (int) $message->occurrences,
            'opened_at' => str_replace(' ', 'T', $message->opened_at).'Z',
        ], JSON_THROW_ON_ERROR);
        $timestamp = (string) time();

        return $this->post($destination->url, $body, [
            'Idempotency-Key' => $message->public_id,
            'X-CorrelateOps-Timestamp' => $timestamp,
            'X-CorrelateOps-Signature' => $destination->signature($timestamp, $body),
        ]);
    }

    private function post(string $url, string $body, array $headers): DeliveryResult
    {
        if (! extension_loaded('curl')) {
            return new DeliveryResult(DeliveryOutcome::InvalidConfiguration);
        }
        $curlError = null;
        try {
            $response = $this->http->request('POST', $url, [
                'headers' => $headers + ['Content-Type' => 'application/json'],
                'body' => $body, 'allow_redirects' => false, 'http_errors' => false,
                'connect_timeout' => 0.5, 'timeout' => 2.0, 'decode_content' => false,
                'curl' => [CURLOPT_MAXFILESIZE => 65536],
                'on_stats' => static function (TransferStats $stats) use (&$curlError): void {
                    $error = $stats->getHandlerErrorData();
                    $curlError = is_int($error) ? $error : null;
                },
            ]);

            return intdiv($response->getStatusCode(), 100) === 2
                ? new DeliveryResult(DeliveryOutcome::Accepted)
                : DeliveryResult::fromResponse($response);
        } catch (Throwable $failure) {
            if ($failure instanceof ConnectException && $curlError === null) {
                return new DeliveryResult(DeliveryOutcome::NetworkFailure);
            }

            return new DeliveryResult(DeliveryOutcome::fromCurlError($curlError));
        }
    }
}
