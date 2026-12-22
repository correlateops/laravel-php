<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\DurationThreshold;
use CorrelateOps\LaravelPhp\Installation\Diagnostics;
use CorrelateOps\LaravelPhp\LocalEventStore;
use CorrelateOps\LaravelPhp\MonitoringSettings;
use CorrelateOps\LaravelPhp\SettingsProblem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/** @internal */
final readonly class DashboardController
{
    public function __construct(
        private LocalEventStore $store,
        private DashboardData $data,
        private OverviewData $overview,
        private SignalData $signals,
        private EventInvestigation $investigation,
        private CollectorData $collectors,
        private SlowQueryData $queries,
        private AlertData $alerts,
        private ReportRule $reportRule,
        private IncidentData $incidents,
        private MonitoringSettings $preferences,
        private Diagnostics $diagnostics,
        private RecentChanges $changes,
    ) {}

    public function overview(Request $request): Response
    {
        return $this->screen($request, 'overview');
    }

    public function exceptions(Request $request, ?string $fingerprint = null): Response
    {
        return $this->screen($request, 'exceptions', $fingerprint);
    }

    public function slowRequests(Request $request): Response
    {
        return $this->screen($request, 'slow-requests');
    }

    public function outgoingHttp(Request $request): Response
    {
        return $this->screen($request, 'outgoing-http');
    }

    public function jobs(Request $request): Response
    {
        return $this->screen($request, 'jobs');
    }

    public function slowQueries(Request $request): Response
    {
        return $this->screen($request, 'slow-queries');
    }

    public function events(Request $request): Response
    {
        return $this->screen($request, 'events');
    }

    public function signals(Request $request, ?string $signalId = null): Response
    {
        return $this->screen($request, 'signals', signalId: $signalId);
    }

    public function alerts(Request $request, ?string $alertId = null): Response
    {
        return $this->screen($request, 'alerts', alertId: $alertId);
    }

    public function rules(Request $request): Response
    {
        return $this->screen($request, 'alert-rules');
    }

    public function incidents(Request $request, ?string $incidentId = null): Response
    {
        return $this->screen($request, 'incidents', incidentId: $incidentId);
    }

    public function reviewError(Request $request, string $incidentId, string $message): Response
    {
        return $this->screen($request, 'incidents', incidentId: $incidentId, reviewError: $message);
    }

    public function health(Request $request): Response
    {
        return $this->screen($request, 'health');
    }

    public function settings(Request $request): Response
    {
        if (! DashboardRouteCheck::settingsAvailable()) {
            return $this->unavailableSettings();
        }

        return $this->screen($request, 'settings');
    }

    public function saveSettings(Request $request): Response|RedirectResponse
    {
        // A form opened before deployment must still have a return page before we write.
        if (! DashboardRouteCheck::settingsAvailable()) {
            return $this->unavailableSettings();
        }

        $post = $request->post();
        $reset = ($post['action'] ?? null) === 'reset';
        if (array_key_exists('preview', $post)) {
            return $this->screen($request, 'settings');
        }
        $actor = (int) $request->user('correlateops')->getAuthIdentifier();
        $action = $reset ? 'settings.reset' : 'settings.save';
        try {
            if (! $reset && (($post['action'] ?? null) !== 'save' || ! is_array($post['values'] ?? null))) {
                throw new SettingsProblem('Invalid settings form. Refresh and try again.', 422);
            }
            $this->preferences->save(
                is_string($post['version'] ?? null) ? $post['version'] : '',
                $reset ? null : $post['values'],
                ($post['confirm'] ?? null) === '1',
            );
        } catch (SettingsProblem $problem) {
            if ($problem->getCode() === 409) {
                $this->changes->record($action, $actor, saved: false);
            }

            return $this->screen($request, 'settings', settingsProblem: $problem);
        }
        $this->changes->record($action, $actor);

        return redirect()->route('correlateops.dashboard.settings')
            ->with('correlateops.settings', $reset ? 'Defaults restored.' : 'Settings saved.');
    }

    private function unavailableSettings(): Response
    {
        return response()->view('correlateops::action-error', [
            'heading' => 'Settings unavailable',
            'message' => 'No changes were saved. Check the dashboard routes. If routes are cached, run php artisan route:cache.',
            'section' => 'health',
        ], 503);
    }

    public function asset(string $asset): Response
    {
        $type = match ($asset) {
            'dashboard.css' => 'text/css',
            'dashboard.js' => 'text/javascript',
            default => abort(404),
        };

        return response(file_get_contents(__DIR__.'/../../resources/assets/'.$asset), 200, ['Content-Type' => $type]);
    }

    private function screen(
        Request $request, string $section, ?string $fingerprint = null, ?string $signalId = null,
        ?string $alertId = null, ?string $incidentId = null, ?string $reviewError = null,
        ?SettingsProblem $settingsProblem = null,
    ): Response {
        $service = $this->store->service();
        $environment = config('app.env', 'production');
        $release = config('correlateops.release');
        $ranges = [1 => 'Last hour', 24 => 'Last 24 hours', 168 => 'Last 7 days'];
        $detail = $fingerprint !== null || $incidentId !== null || $signalId !== null || $alertId !== null;
        $location = DashboardLocation::filters($section, DashboardLocation::requestQuery($request), $detail);
        $hours = (int) ($location['hours'] ?? 24);
        $page = (int) ($location['page'] ?? 1);
        $returnPage = (int) ($location['from'] ?? 1);
        $status = $location['status'] ?? ($section === 'alerts' ? 'all' : 'active');
        $incidentDraft = $request->attributes->get('incidentDraft');
        $evidence = $incidentId !== null && ! $incidentDraft && $reviewError === null && ($location['view'] ?? null) === 'evidence';
        $reviewTab = $incidentId !== null && ($reviewError !== null || (! $incidentDraft && ($location['view'] ?? null) === 'review'));
        $filters = array_diff_key($location, ['hours' => true, 'page' => true]);
        $clock = new DashboardTime(config('app.timezone', 'UTC'));
        $inspectQueue = isset($location['queue']);
        $invalidLookup = $section === 'events' && $request->query->has('event') && ! isset($filters['event']);
        $error = $this->store->configurationError();
        $snapshot = $this->preferences->inspect();
        $capture = $snapshot->config;
        $enabled = $capture->get('correlateops.enabled') === true;
        $data = [];
        if ($error !== null) {
            $service = $environment = 'Unconfigured';
            $release = null;
        } else {
            try {
                if ($section === 'settings') {
                    $data['preferences'] = $snapshot->state();
                    $data['changes'] = $this->changes->read();
                    try {
                        $data['dependencies'] = RuleCapture::dependencies($this->store->events(), $service, $environment);
                    } catch (Throwable) {
                        $data['dependencies'] = ['collectors' => [], 'limited' => true];
                    }
                    $post = $request->post();
                    $values = is_array($post['values'] ?? null) ? $post['values'] : [];
                    if ($settingsProblem === null && $request->isMethod('post')) {
                        try {
                            $data['preview'] = $this->preferences->previewRetention(
                                $data['preferences'], is_string($post['version'] ?? null) ? $post['version'] : '', $values,
                            );
                        } catch (SettingsProblem $problem) {
                            $settingsProblem = $problem;
                        }
                    }
                    if ($request->isMethod('post') && $settingsProblem?->getCode() !== 409) {
                        $data['draft'] = $this->preferences->draft($values);
                    }
                } elseif ($section === 'health') {
                    if (! $this->store->available()) {
                        $error = 'Local storage is unavailable.';
                    } else {
                        $data = $this->overview->diagnostics($inspectQueue, $snapshot);
                    }
                } elseif (in_array($section, ['slow-requests', 'outgoing-http', 'jobs'], true)) {
                    $data = $this->collectors->report(
                        $this->store->events(), $service, $environment, $section, $hours, $page, $filters, $capture,
                    );
                } elseif ($section === 'slow-queries') {
                    $data = $this->queries->read($this->store->events(), $service, $environment, $hours, $page, $filters);
                    $data['queryFilters'] = $filters;
                    $data['threshold'] = DurationThreshold::query($capture);
                } elseif ($section === 'events') {
                    $events = $this->store->events();
                    if (isset($filters['event'])) {
                        if (isset($filters['origin']) && ! app('router')->has('correlateops.dashboard.'.$filters['origin']['screen'])) {
                            unset($filters['origin']);
                        }
                        $data['record'] = $this->investigation->read($events, $service, $environment, $filters['event'], $filters);
                        if (! isset($data['record']['origin'])) {
                            unset($filters['origin']);
                        }
                        $data['page'] = max(1, min(50, $page));
                    } else {
                        $data = $this->data->read($events, $service, $environment, $hours, $section, $page, kind: $filters['kind'] ?? null);
                    }
                    $data['queryFilters'] = $filters;
                } elseif ($section === 'signals') {
                    $data = $this->signals->read($this->store->events(), $service, $environment, $hours, $page, $signalId);
                } elseif ($section === 'incidents') {
                    $data = $this->incidents->read($this->store->events(), $service, $environment, $page, $incidentId, $status, $evidence);
                } elseif ($section === 'alerts' || $section === 'alert-rules') {
                    // A supplied but malformed filter must never broaden the results.
                    $rule = $location['rule'] ?? ($request->query->has('rule') ? false : null);
                    if ($section === 'alert-rules') {
                        $rule = $request->attributes->get('ruleDraft')['id'] ?? $rule;
                    }
                    $data = $this->alerts->read($this->store->events(), $service, $environment, $section, $page, $alertId, $status, $rule);
                    $newRule = $section === 'alert-rules' && ! isset($location['rule']) && ! $request->attributes->has('ruleDraft');
                    if ($newRule && isset($location['example'])) {
                        $data['firstAlertExample'] = FirstAlert::installed($this->store->events());
                    } elseif ($newRule && $request->query->has('report')) {
                        $data['reportSelection'] = $location['report'] ?? 'unavailable';
                        if (empty($data['monitors'])) {
                            $data['reportNeedsMonitors'] = true;
                        } else {
                            $data['reportPreview'] = $this->reportRule->preview($data['reportSelection']);
                            $data['missingReport'] = $data['reportPreview'] === null;
                        }
                    }
                } else {
                    $data = $this->data->read($this->store->events(), $service, $environment, $hours, $section, $page, $fingerprint);
                    if ($section === 'overview') {
                        $data['overview'] = $this->overview->read($hours);
                        if ($data['total'] < 2 || isset($location['setup'])) {
                            $data['overview'] += $this->overview->setup(isset($location['setup']));
                        }
                    }
                }
            } catch (SettingsProblem $problem) {
                $error = $problem->getMessage();
            } catch (Throwable) {
                $error = 'Local storage is unavailable.';
            }
        }

        if ($section === 'health') {
            $data['diagnosis'] = $this->diagnostics->inspect(health: $data, inspectQueue: $inspectQueue, snapshot: $snapshot);
        }
        $missing = match (true) {
            $signalId !== null => ! isset($data['signal']),
            $alertId !== null => ! isset($data['alert']),
            $incidentId !== null => ! isset($data['incident']),
            default => (isset($data['queryFilters']['group']) || $fingerprint !== null) && empty($data['rows']),
        };
        if ($section === 'alert-rules' && isset($rule)) {
            $missing = ! in_array($rule, array_column($data['rows'] ?? [], 'public_id'), true);
        }
        if (! empty($data['missingRule']) || ! empty($data['missingReport'])) {
            $missing = true;
        }
        if (isset($data['queryFilters']['event'])) {
            $missing = $data['record'] === null;
        }
        $reviewTab = $reviewTab && ! empty($data['reviewsInstalled'])
            && in_array($data['incident']->status ?? null, ['resolved', 'closed'], true);
        $data['settingsUnavailable'] = $snapshot->revision() === null;
        $data['sections'] = DashboardRoutes::navigation(app('router'), $section === 'settings' || DashboardRouteCheck::settingsAvailable());
        if (isset($data['sections']['alert-rules']) && ($section === 'slow-queries' || isset($data['collector']))) {
            $data['ruleSelection'] = ReportRule::fromReport($section, $request->query(), $location, $data['rows'] ?? []);
        }
        $data['canRespond'] = app('router')->has(DashboardRoutes::PREFIX.'respond');
        $data['sectionTitle'] = DashboardRoutes::SCREENS[$section];
        $responseStatus = $settingsProblem?->getCode() ?? ($reviewError !== null || $invalidLookup ? 422 : 200);

        return response()->view('correlateops::dashboard', $data + compact(
            'section', 'service', 'environment', 'release', 'capture', 'ranges', 'hours', 'enabled', 'error', 'clock', 'inspectQueue', 'invalidLookup',
            'fingerprint', 'signalId', 'alertId', 'incidentId', 'status', 'returnPage', 'evidence', 'reviewTab', 'reviewError', 'settingsProblem', 'incidentDraft'
        ), $error !== null ? 503 : ($missing ? 404 : $responseStatus));
    }
}
