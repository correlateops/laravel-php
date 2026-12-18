<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;

/** @internal */
final readonly class HttpFailureCapture
{
    public function __construct(
        private EventDelivery $delivery,
        private string $endpoint,
        private bool $failures = true,
        private ?int $threshold = null,
    ) {}

    public function received(ResponseReceived $event): void
    {
        $status = $event->response->status();
        if ($this->failures && $status >= 400 && $status <= 599) {
            $this->capture($event->request, $status);
        }
        if ($this->threshold !== null && $event->response->transferStats instanceof TransferStats) {
            // Normalize to nanosecond precision before truncating to whole milliseconds.
            $milliseconds = round(($event->response->transferStats->getTransferTime() ?? 0) * 1000, 6);
            if ($milliseconds >= $this->threshold && $milliseconds < PHP_INT_MAX) {
                $this->capture($event->request, $status, (int) $milliseconds);
            }
        }
    }

    public function failed(ConnectionFailed $event): void
    {
        $this->capture($event->request, null);
    }

    private function capture(Request $request, ?int $status, ?int $duration = null): void
    {
        $this->delivery->capture(function () use ($request, $status, $duration): ?array {
            $uri = $request->toPsrRequest()->getUri();
            $endpoint = parse_url($this->endpoint);
            $defaultPort = $uri->getScheme() === 'http' ? 80 : 443;
            if ($uri->getScheme() === ($endpoint['scheme'] ?? null) && strcasecmp($uri->getHost(), $endpoint['host'] ?? '') === 0
                && ($uri->getPort() ?? $defaultPort) === ($endpoint['port'] ?? $defaultPort)
                && preg_match('~\A/api/v1/organizations/[^/]+/events(?:/batch)?/?\z~', $uri->getPath())) {
                return null;
            }

            $payload = ['method' => HttpMethod::safe($request->method())];
            if ($status === null) {
                $payload['failure'] = 'connection';
            } else {
                $payload['status_code'] = $status;
            }

            if ($duration !== null) {
                $payload['duration_ms'] = $duration;
            }

            return [
                'event_type' => 'custom.operational_event',
                'attributes' => ['sdk_kind' => $duration === null ? 'http_failure' : 'slow_http'],
                'payload' => $payload,
            ];
        });
    }
}
