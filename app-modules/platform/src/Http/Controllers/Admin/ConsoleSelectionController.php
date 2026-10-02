<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Data\ConsoleSelectionData;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Operator console: which brand and event the operator is looking at
 * (ROADMAP slice 18). No capability beyond `platform.access-admin`, which
 * the route group already requires — choosing what to look at is not an
 * operation on anything (ADR-0015).
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
class ConsoleSelectionController
{
    public function update(
        ConsoleSelectionData $data,
        ConsoleSelection $selection,
        ConsoleEventSources $sources,
        ConsoleScope $scope,
    ): RedirectResponse {
        // A brand user always works inside one of their brands (#163): no
        // "All brands", and no brand they hold no role on.
        if ($data->brandId === null && ! $scope->allBrandsAllowed()) {
            throw ValidationException::withMessages([
                'brandId' => __('Pick one of your brands.'),
            ]);
        }

        // Checked against every brand the user may switch to, not the one
        // they are working in (`allows()` is the active brand only): for a
        // brand user the held brands with console entry — switching to one
        // without it would strand them on a 403 with no bar to switch back.
        $switchable = $scope->allBrandsAllowed() ? $scope->brandIds() : $scope->enterableBrandIds();

        if ($data->brandId !== null && ! in_array($data->brandId, $switchable, true)) {
            throw ValidationException::withMessages([
                'brandId' => __('That brand is not one you hold a role on.'),
            ]);
        }

        // The event check below reads through the brand hatch, which for a
        // brand user reaches the active brand only: make the brand being
        // switched to the active one, so its events are the ones visible.
        if (! $scope->allBrandsAllowed() && $data->brandId !== null) {
            $scope->activate($data->brandId);
        }

        $eventId = $data->eventId;

        if ($eventId !== null) {
            $known = collect($sources->eventsFor($data->brandId))->firstWhere('id', $eventId);

            // Unknown to every source, or known but somebody else's: a
            // source is free to ignore the brand it was handed, so the
            // brand the event names is what decides.
            if ($known === null || ($data->brandId !== null && $known['brandId'] !== $data->brandId)) {
                throw ValidationException::withMessages([
                    'eventId' => __('That event is not one of the selected brand\'s.'),
                ]);
            }
        }

        $previousBrand = $selection->brandId();

        $selection->select($data->brandId, $eventId);

        return $this->followSelection($previousBrand, $data->brandId, $eventId);
    }

    /**
     * D-SEL-04: on an event-addressed page the URL names the event, so a
     * switch has to move the page with it — otherwise the bar says SX32
     * while the page still shows SX31. Lists stay where they are.
     */
    private function followSelection(?string $previousBrand, ?string $brandId, ?string $eventId): RedirectResponse
    {
        try {
            $route = app('router')->getRoutes()->match(Request::create(url()->previous()));
        } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
            return back();
        }

        if (! in_array('event', $route->parameterNames(), true)) {
            return back();
        }

        if ($eventId === null || $brandId !== $previousBrand) {
            return to_route('admin.events.index');
        }

        $name = $route->getName();

        return $route->parameterNames() === ['event'] && $name !== null
            ? to_route($name, ['event' => $eventId])
            : to_route('admin.events.show', ['event' => $eventId]);
    }
}
