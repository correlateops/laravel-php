<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\TransferStats;
use InvalidArgumentException;
use Throwable;

final readonly class EventClient
{
    /** @param array<string, mixed> $config */
    public function __construct(private ClientInterface $http, private array $config) {}

    public function configurationError(): ?string
    {
        if (array_key_exists('driver', $this->config) && $this->config['driver'] !== 'remote') {
            return 'HTTP delivery requires the remote driver.';
        }
        $endpoint = $this->config['endpoint'] ?? null;
        $token = $this->config['token'] ?? null;
        $uuid = '[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}';
        $origin = ($this->config['allow_local_http'] ?? false) === true
            ? '(?:https://[a-zA-Z0-9.-]+|http://(?:localhost|127\.0\.0\.1|\[::1\]))'
            : 'https://[a-zA-Z0-9.-]+';
        if (! is_string($endpoint) || ! filter_var($endpoint, FILTER_VALIDATE_URL)
            || ! preg_match("~\\A{$origin}(?::[0-9]+)?/api/v1/organizations/{$uuid}/events\\z~", $endpoint)) {
            return 'Set CORRELATEOPS_ENDPOINT to the full HTTPS organization events URL. For loopback HTTP only, set CORRELATEOPS_ALLOW_LOCAL_HTTP=true.';
        }
        if (! is_string($token) || ! preg_match("~\\Aesc_{$uuid}\\.[a-zA-Z0-9_-]+\\z~", $token)) {
            return 'Set CORRELATEOPS_TOKEN to an Event Source credential.';
        }
        return EventPayload::configurationError($this->config);
    }

    /** @param array<string, mixed> $event */
    public function send(array $event): ?string
    {
        try {
            return $this->deliver($this->prepare($event))->diagnostic();
        } catch (Throwable) {
            return $this->configurationError() ?? DeliveryOutcome::TransportFailure->diagnostic();
        }
    }

    /** @param array<string, mixed> $event */
    public function prepare(array $event): PreparedEvent
    {
        if ($error = $this->configurationError()) {
            throw new InvalidArgumentException($error);
        }

        return PreparedEvent::capture(
            $event,
            $this->config['service'],
            $this->config['release'] ?? null,
            $this->destination(),
        );
    }

    /** @internal
     * @param  list<array<string, mixed>>  $events
     */
    public function prepareBatch(array $events): PreparedBatch
    {
        if ($error = $this->configurationError()) {
            throw new InvalidArgumentException($error);
        }

        return PreparedBatch::capture(
            $events,
            $this->config['service'],
            $this->config['release'] ?? null,
            $this->destination(true),
        );
    }

    private function endpoint(bool $batch): string
    {
        return $this->config['endpoint'].($batch ? '/batch' : '');
    }

    private function destination(bool $batch = false): string
    {
        $credentialId = explode('.', $this->config['token'], 2)[0];

        return hash('sha256', $this->endpoint($batch)."\0".$credentialId);
    }

    public function deliver(PreparedEvent|PreparedBatch $report): DeliveryOutcome
    {
        return $this->attempt($report)->outcome;
    }

    public function attempt(PreparedEvent|PreparedBatch $report): DeliveryResult
    {
        if ($this->configurationError() !== null) {
            return new DeliveryResult(DeliveryOutcome::InvalidConfiguration);
        }
        $batch = $report instanceof PreparedBatch;
        if ($report->destination !== $this->destination($batch)) {
            return new DeliveryResult(DeliveryOutcome::DestinationChanged);
        }

        $curlError = null;
        try {
            $url = $this->endpoint($batch);
            $response = $this->http->request('POST', $url, [
                ...(str_starts_with($url, 'http://') ? ['proxy' => ''] : []),
                'headers' => [
                    'Authorization' => 'Bearer '.$this->config['token'],
                    'Idempotency-Key' => $report->id,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
                'body' => $report->body,
                'on_stats' => static function (TransferStats $stats) use (&$curlError): void {
                    $error = $stats->getHandlerErrorData();
                    $curlError = is_int($error) ? $error : null;
                },
                'connect_timeout' => 0.25,
                'timeout' => 0.75,
                'allow_redirects' => false,
                'http_errors' => false,
            ]);

            return DeliveryResult::fromResponse($response);
        } catch (Throwable) {
            return new DeliveryResult(DeliveryOutcome::fromCurlError($curlError));
        }
    }
}
