<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\Alerts\AlertManager;
use CorrelateOps\LaravelPhp\Alerts\AlertProblem;
use CorrelateOps\LaravelPhp\Alerts\MonitorRule;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** @internal */
final readonly class AlertActions
{
    public function __construct(
        private AlertManager $manager,
        private DashboardController $dashboard,
        private RecentChanges $changes,
    ) {}

    public function rules(Request $request, ?string $ruleId = null): Response
    {
        return $this->perform($request, 'alert-rules', function (int $actor) use ($request, $ruleId): ?Response {
            $version = $ruleId ? $this->version($request) : null;
            if ($request->post('action') === 'preview') {
                $preview = $this->manager->preview($request->post());
                $name = $request->post('name');
                $preview['name'] = MonitorRule::safeText($name, 80) ? $name : '';
                $preview['severity'] = $request->post('severity');
                $preview['id'] = $ruleId;
                $preview['version'] = $version;
                $request->attributes->set('ruleDraft', $preview);

                return $this->dashboard->rules($request);
            }
            if ($ruleId === null) {
                if ($request->post('action', 'save') !== 'save') {
                    throw new AlertProblem('Choose a valid rule action.', 422);
                }
                $reference = $this->manager->createWithReference($request->post(), $actor);
                $this->changes->record('rule.create', $actor, $reference);

                return null;
            }

            $action = is_string($request->post('action')) ? $request->post('action') : '';
            try {
                $changed = $this->manager->changeWithResult(
                    $ruleId, $version, $action, $request->post(), $actor,
                    restartConfirmed: $request->post('confirm_restart') === '1',
                );
            } catch (AlertProblem $problem) {
                if ($problem->getCode() === 409) {
                    $this->changes->record('rule.'.$action, $actor, $ruleId, false);
                }
                throw $problem;
            }
            if ($changed) {
                $this->changes->record('rule.'.$action, $actor, $ruleId);
            }

            if ($action === 'delete') {
                $page = AlertData::returnPage($request->query('page'));

                return redirect()->route('correlateops.dashboard.alert-rules', $page > 1 ? ['page' => $page] : [])
                    ->with('correlateops.rule_deleted', true);
            }

            $message = match ($action) {
                'enable' => 'Rule enabled.',
                'disable' => 'Rule disabled.',
                'save' => $changed ? 'Rule saved.' : 'No changes to save.',
            };

            return redirect()->route('correlateops.dashboard.alert-rules', ['rule' => $ruleId])
                ->withFragment('rule-'.$ruleId)->with('correlateops.rule_result.'.$ruleId, $message);
        });
    }

    public function respond(Request $request, string $alertId, string $action): Response
    {
        $filters = DashboardLocation::filters('alerts', $request->query(), true);
        $rule = $filters['rule'] ?? ($request->query->has('rule') ? false : null);
        $params = ['alertId' => $alertId] + $filters;

        return $this->perform($request, 'alerts', function (int $actor) use ($request, $alertId, $action, $rule): void {
            $reason = $request->post('reason');
            $this->manager->transition($alertId, $this->version($request), $action, is_string($reason) ? $reason : null, $actor, $rule);
        }, $params);
    }

    private function version(Request $request): int
    {
        $version = $request->post('version');
        if (! is_string($version) || ! preg_match('/\A[1-9][0-9]{0,9}\z/', $version)) {
            throw new AlertProblem('Refresh the page before submitting this change.', 422);
        }

        return (int) $version;
    }

    private function perform(Request $request, string $section, callable $operation, array $params = []): Response
    {
        try {
            $response = $operation((int) $request->user('correlateops')->getAuthIdentifier());

            return $response ?? redirect()->route('correlateops.dashboard.'.$section, $params);
        } catch (AlertProblem $e) {
            $problem = $e;
        } catch (UniqueConstraintViolationException) {
            $problem = AlertProblem::invalid(['name' => 'A rule with this name already exists. Choose a different name.'], 409);
        } catch (Throwable) {
            $problem = new AlertProblem('Check local storage and the Alerts migration, then try again.', 503);
        }

        $message = $problem->getMessage();
        $status = $problem->getCode();
        if ($section === 'alert-rules' && $problem->errors) {
            $draft = [
                'id' => $request->route('ruleId'), 'version' => $request->post('version'), 'errors' => $problem->errors,
            ];
            if (! in_array($request->post('action'), ['enable', 'delete'], true)) {
                $draft += RuleDraft::from($request->post(), $problem->errors);
            }
            $request->attributes->set('ruleDraft', $draft);
            $response = $this->dashboard->rules($request);

            return $response->isSuccessful() ? $response->setStatusCode($status) : $response;
        }

        $target = $params;
        if ($section === 'alert-rules' && $request->route('ruleId')) {
            $target = ['rule' => $request->route('ruleId')] + DashboardLocation::filters($section, $request->query());
        }

        return response()->view('correlateops::action-error', compact('message', 'section', 'status', 'target'), $status);
    }
}
