<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp;

use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Support\Carbon;

/** @internal */
final readonly class SlowRequestCapture
{
    public function __construct(
        private EventDelivery $delivery,
        private Kernel $kernel,
        private int $threshold,
    ) {}

    public function handled(RequestHandled $event): void
    {
        $this->delivery->capture(function () use ($event): ?array {
            $start = $this->kernel->requestStartedAt();
            if ($start === null) {
                return null;
            }
            $elapsed = (int) $start->diffInMilliseconds(Carbon::now(), false);
            if ($elapsed < $this->threshold) {
                return null;
            }

            $route = RouteTemplate::safe($event->request->route()?->uri());

            return [
                'event_type' => 'custom.operational_event',
                'attributes' => array_filter(['sdk_kind' => 'slow_request', 'route' => $route]),
                'payload' => [
                    'duration_ms' => $elapsed,
                    'method' => HttpMethod::safe($event->request->getRealMethod()),
                    'status_code' => $event->response->getStatusCode(),
                ],
            ];
        });
    }
}
