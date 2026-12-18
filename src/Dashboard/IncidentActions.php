<?php

declare(strict_types=1);

namespace CorrelateOps\LaravelPhp\Dashboard;

use CorrelateOps\LaravelPhp\Incidents\IncidentManager;
use CorrelateOps\LaravelPhp\Incidents\IncidentProblem;
use CorrelateOps\LaravelPhp\Incidents\IncidentText;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** @internal */
final readonly class IncidentActions
{
    public function __construct(private IncidentManager $manager, private DashboardController $dashboard) {}

    public function __invoke(Request $request): Response
    {
        $declaring = $request->routeIs('correlateops.dashboard.declare');
        $action = $declaring ? 'declare' : $request->route('action');
        $section = $declaring ? 'alerts' : 'incidents';
        $target = $declaring ? ['alertId' => $request->route('alertId')] : ['incidentId' => $request->route('incidentId')];
        $target += DashboardLocation::filters($section, $request->query(), true);
        try {
            $actor = (int) $request->user('correlateops')->getAuthIdentifier();
            $version = $request->post('version');
            if (! is_string($version) || ! preg_match('/\A[1-9][0-9]{0,9}\z/', $version)) {
                throw new IncidentProblem('Refresh the page before submitting this change.', 422);
            }
            if ($declaring) {
                $id = $this->manager->declare($request->route('alertId'), (int) $version, $request->post(), $actor);
            } else {
                $id = $request->route('incidentId');
                $input = $request->post();
                unset($input['_token'], $input['version']);
                $this->manager->change($id, (int) $version, $action, $input, $actor);
                if ($action === 'close') {
                    return redirect()->route('correlateops.dashboard.incidents', [
                        'incidentId' => $id, 'view' => 'review', 'status' => 'closed',
                    ]);
                }
            }

            return redirect()->route('correlateops.dashboard.incidents', $declaring ? ['incidentId' => $id] : $target);
        } catch (IncidentProblem $e) {
            $message = $e->getMessage();
            $status = $e->getCode();
            if ($status === 422 && is_string($version) && preg_match('/\A[1-9][0-9]{0,9}\z/', $version)) {
                $fields = IncidentText::responseDraft($action, $request->post());
                if ($fields) {
                    $field = $e->field;
                    $request->attributes->set('incidentDraft', compact('action', 'message', 'version', 'fields', 'field'));
                    if ($action === 'close') {
                        return $this->dashboard->reviewError($request, $id, $message);
                    }
                    $response = $declaring
                        ? $this->dashboard->alerts($request, $target['alertId'])
                        : $this->dashboard->incidents($request, $target['incidentId']);

                    return $response->isSuccessful() ? $response->setStatusCode(422) : $response;
                }
            }
        } catch (UniqueConstraintViolationException) {
            $message = 'This record changed. Refresh before trying again.';
            $status = 409;
        } catch (Throwable) {
            $message = 'Check local storage and the Incidents migration, then try again.';
            $status = 503;
        }

        return response()->view('correlateops::action-error', compact('message', 'section', 'status', 'target'), $status);
    }
}
