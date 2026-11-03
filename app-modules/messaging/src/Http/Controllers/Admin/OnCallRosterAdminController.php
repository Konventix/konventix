<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Messaging\Actions\AddOnCallOverride;
use Konventix\Messaging\Actions\RemoveOnCallOverride;
use Konventix\Messaging\Actions\SaveOnCallPattern;
use Konventix\Messaging\Data\ChainMemberData;
use Konventix\Messaging\Data\OnCallOverrideData;
use Konventix\Messaging\Data\OnCallOverrideInputData;
use Konventix\Messaging\Data\OnCallPatternInputData;
use Konventix\Messaging\Data\OnCallSlotData;
use Konventix\Messaging\Data\OnCallSlotInputData;
use Konventix\Messaging\Models\OnCallOverride;
use Konventix\Messaging\Models\OnCallSlot;
use Konventix\Messaging\Notices\StoredOnCallRoster;
use Konventix\Messaging\Queries\OnCallRosterQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Users\UserDirectory;

/**
 * Operator console: Notifications → On call (#649 AP6, D-NTF-10/-11). One
 * plan per operator: the weekly pattern as a grid, the exceptions (swap,
 * holiday, event weekend) as a list, who is on call right now, and the gaps
 * in the next seven days, so a hole is seen before a notice falls into it.
 * Everything is shown on the roster's clock (`OnCallZone`). Operator-level,
 * `messaging.manage-notice-chains` (operator-only), the same capability as
 * the chains page; the person search is the chains page's. Authorization
 * comes first on every action.
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
final class OnCallRosterAdminController
{
    private const int GAP_DAYS = 7;

    private const int GAP_LIMIT = 20;

    private const string LOCAL_FORMAT = 'Y-m-d H:i';

    public function index(OperatorContext $operators, ActionDispatcher $dispatcher, UserDirectory $directory, StoredOnCallRoster $roster): Response
    {
        $operatorId = $this->operatorId($operators);
        $overrides = $dispatcher->query(OnCallRosterQuery::class, $operatorId)->where('ends_at', '>', now())->get();
        $slots = OnCallSlot::query()->where('operator_id', $operatorId)->orderBy('weekday')->orderBy('starts_at_time')->orderBy('ends_at_time')->orderBy('id')->get();

        $now = CarbonImmutable::now();
        $plan = $roster->planFor($operatorId, $now);
        $onCall = $plan->usersAt($now);
        $gaps = $plan->gaps($now, $now->addDays(self::GAP_DAYS));

        $names = $directory->namesFor(array_values(array_unique(array_filter([
            ...$slots->pluck('user_id')->all(),
            ...$overrides->pluck('user_id')->all(),
            ...$onCall,
        ]))));
        $member = fn (string $id): ChainMemberData => new ChainMemberData(id: $id, name: $names[$id]['name'] ?? null, email: $names[$id]['email'] ?? null, lacksAccess: []);

        $grouped = [];

        foreach ($slots as $slot) {
            $key = $slot->weekday.'|'.substr($slot->starts_at_time, 0, 5).'|'.substr($slot->ends_at_time, 0, 5);
            $grouped[$key] ??= ['weekday' => $slot->weekday, 'startsAt' => substr($slot->starts_at_time, 0, 5), 'endsAt' => substr($slot->ends_at_time, 0, 5), 'members' => []];
            $grouped[$key]['members'][] = $member($slot->user_id);
        }

        return Inertia::render('admin/notifications/on-call/Index', [
            'zone' => $plan->zone,
            'slots' => array_values(array_map(fn (array $slot): OnCallSlotData => new OnCallSlotData(
                weekday: $slot['weekday'],
                startsAt: $slot['startsAt'],
                endsAt: $slot['endsAt'],
                members: $slot['members'],
            ), $grouped)),
            'overrides' => $overrides->map(fn (OnCallOverride $override): OnCallOverrideData => new OnCallOverrideData(
                id: $override->id,
                startsAt: $override->starts_at->setTimezone($plan->zone)->format(self::LOCAL_FORMAT),
                endsAt: $override->ends_at->setTimezone($plan->zone)->format(self::LOCAL_FORMAT),
                member: $override->user_id === null ? null : $member($override->user_id),
                note: $override->note,
                active: $override->starts_at->lte($now),
            ))->values()->all(),
            'onCall' => [
                'members' => array_map($member, $onCall),
                'overridden' => $plan->overriddenAt($now),
                'asOf' => $now->setTimezone($plan->zone)->format(self::LOCAL_FORMAT),
            ],
            'gaps' => array_map(fn (array $gap): array => [
                'startsAt' => $gap[0]->setTimezone($plan->zone)->format(self::LOCAL_FORMAT),
                'endsAt' => $gap[1]->setTimezone($plan->zone)->format(self::LOCAL_FORMAT),
            ], array_slice($gaps, 0, self::GAP_LIMIT)),
            'limits' => ['maxSlots' => SaveOnCallPattern::MAX_SLOTS, 'maxPeople' => SaveOnCallPattern::MAX_PEOPLE],
        ]);
    }

    public function savePattern(Request $request, OperatorContext $operators, ActionDispatcher $dispatcher): RedirectResponse
    {
        $operatorId = $this->operatorId($operators);

        // Validated after the capability: a Data parameter would validate
        // first and answer 422 to a caller who may not know the page exists.
        $dispatcher->query(OnCallRosterQuery::class, $operatorId);

        $data = OnCallPatternInputData::validateAndCreate($request->all());
        $dispatcher->dispatch(SaveOnCallPattern::class, $operatorId, array_map(fn (OnCallSlotInputData $slot): array => [
            'weekday' => $slot->weekday,
            'startsAt' => $slot->startsAt,
            'endsAt' => $slot->endsAt,
            'userIds' => $slot->userIds,
        ], $data->slots));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('On-call pattern saved.')]);

        return to_route('admin.notifications.on-call.index');
    }

    public function addOverride(Request $request, OperatorContext $operators, ActionDispatcher $dispatcher, StoredOnCallRoster $roster): RedirectResponse
    {
        $operatorId = $this->operatorId($operators);
        $dispatcher->query(OnCallRosterQuery::class, $operatorId);

        $data = OnCallOverrideInputData::validateAndCreate($request->all());
        $zone = $roster->planFor($operatorId)->zone;

        $dispatcher->dispatch(
            AddOnCallOverride::class,
            $operatorId,
            $this->instant($data->startsAt, $zone, 'startsAt'),
            $this->instant($data->endsAt, $zone, 'endsAt'),
            $data->userIds,
            $data->note,
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Exception added.')]);

        return to_route('admin.notifications.on-call.index');
    }

    public function removeOverride(OperatorContext $operators, ActionDispatcher $dispatcher, string $override): RedirectResponse
    {
        $row = $dispatcher->query(OnCallRosterQuery::class, $this->operatorId($operators))->whereKey($override)->firstOrFail();

        $dispatcher->dispatch(RemoveOnCallOverride::class, $row);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Exception removed.')]);

        return to_route('admin.notifications.on-call.index');
    }

    /**
     * What the operator typed on the roster's clock, as an instant. A time
     * the clocks skip (spring forward) lands an hour on, as Carbon resolves it.
     */
    private function instant(string $typed, string $zone, string $field): CarbonImmutable
    {
        $at = CarbonImmutable::createFromFormat('Y-m-d\TH:i', $typed, $zone);

        if ($at === null) {
            throw ValidationException::withMessages([$field => __('Enter a date and time.')]);
        }

        return $at->utc();
    }

    private function operatorId(OperatorContext $operators): string
    {
        return $operators->id() ?? abort(404);
    }
}
