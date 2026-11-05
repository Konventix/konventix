<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Admin;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Event\Actions\AnnounceEvent;
use Konventix\Event\Actions\ArchiveEvent;
use Konventix\Event\Actions\CancelEvent;
use Konventix\Event\Actions\ConcludeEvent;
use Konventix\Event\Actions\CreateEvent;
use Konventix\Event\Actions\PublishEvent;
use Konventix\Event\Actions\StartEvent;
use Konventix\Event\Actions\UndoStartEvent;
use Konventix\Event\Actions\UnpublishEvent;
use Konventix\Event\Actions\UpdateEventDetails;
use Konventix\Event\Data\EventData;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\EventDay;
use Konventix\Event\Models\Venue;
use Konventix\Event\Queries\EditableEventQuery;
use Konventix\Event\Queries\EventsAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;
use Konventix\Platform\Slots\SlotRegistry;

/**
 * Operator console: event management (ADR-0029, ADR-0003 "slots are an
 * activation gate point").
 *
 * ADR-0015 (step 3 addendum §3.2, R19): the list, the dashboard and the
 * finder of the save read through `EventsAdminQuery` (`event.view-events`),
 * the edit page through `EditableEventQuery` (`event.update-event`, with the
 * days, the assigned and the assignable venues as relations of the row);
 * the writes go through the dispatcher. The admin host hardens `BrandScope`
 * to nothing (ADR-0029), which is why both Queries escape it themselves.
 *
 * The dashboard composes Event's own header with contributions from other
 * modules through Platform's `SlotRegistry`; this controller never queries
 * Registration's or Admission's models.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class EventAdminController
{
    use HasDataTableQuery;

    /**
     * The Action behind each lifecycle button. The dashboard offers a button
     * only when the user may run its Action on this event.
     *
     * @var array<string, class-string>
     */
    private const array TRANSITION_ACTIONS = [
        'announce' => AnnounceEvent::class,
        'publish' => PublishEvent::class,
        'unpublish' => UnpublishEvent::class,
        'start' => StartEvent::class,
        'undo-start' => UndoStartEvent::class,
        'conclude' => ConcludeEvent::class,
        'cancel' => CancelEvent::class,
        'archive' => ArchiveEvent::class,
    ];

    public function __construct(
        private readonly SlotRegistry $slots,
        private readonly ModuleGate $modules,
    ) {}

    public function index(Request $request, ConsoleSelection $selection, ConsoleScope $scope, ActionDispatcher $dispatcher): Response
    {
        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'slug', 'starts_at', 'state'], default: 'starts_at');

        if (! $request->filled('sort')) {
            $sort['direction'] = 'desc';
        }

        // Only the brand half of the console selection applies here: an
        // events list is what the event selector points into, so filtering it
        // by the selected event would leave one row and no way back.
        $brand = $this->resolveSelectionFilter($request, 'brand', $selection->brandId());

        $events = $dispatcher->query(
            EventsAdminQuery::class,
            $brand === null ? $scope->brandIds() : [$brand],
            $request->filled('search') ? $request->string('search')->trim()->toString() : null,
        )
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        return Inertia::render('admin/events/Index', [
            'events' => $events->through(fn (Event $event): array => [
                'id' => $event->getKey(),
                'name' => $event->name,
                'slug' => $event->slug,
                'state' => $event->state->value,
                // The instant the wall clock is in the event's zone, ISO 8601
                // with its offset (ADR-0027, ADR-0088): the table words it.
                'startsAt' => $event->startsAtInstant()->toIso8601String(),
                'timezone' => $event->timezone,
            ]),
            'brands' => $this->brandOptions(),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brand]),
        ]);
    }

    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brandId = $request->validate(['brand_id' => ['required', 'ulid', new VisibleBrand]])['brand_id'];
        $data = EventData::validateAndCreate($this->wallClockPayload($request));
        $days = $this->validatedDays($request);

        $event = $dispatcher->dispatch(CreateEvent::class, $brandId, $data, $days);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Event created.')]);

        return to_route('admin.events.edit', $event->getKey());
    }

    public function show(Request $request, string $event, ConsoleScope $scope, ActionDispatcher $dispatcher): Response
    {
        $model = $dispatcher->query(EventsAdminQuery::class, $scope->brandIds())->whereKey($event)->firstOrFail();
        $actor = $this->actor($request);

        return Inertia::render('admin/events/Dashboard', [
            'event' => [
                'id' => $model->getKey(),
                'name' => $model->name,
                'state' => $model->state->value,
                // ADR-0027: always go through the timezone-aware accessors;
                // ISO 8601 with the event zone's offset, worded in the browser
                // on the event's clock (ADR-0088).
                'startsAt' => $model->startsAtInstant()->toIso8601String(),
                'endsAt' => $model->endsAtInstant()->toIso8601String(),
                'timezone' => $model->timezone,
            ],
            'transitions' => $this->transitions($model, $dispatcher),
            // Enforcement point 3 (ADR-0003) for a link *out* of this page
            // rather than a card rendered inside it, so `SlotRegistry`
            // cannot carry it: that registry gates on the *ambient* brand,
            // and the operator admin host resolves none (ADR-0029), so
            // every gateable module's contribution would be hidden here
            // whatever the brand had switched on. `isActiveForBrand()` is
            // the explicit-brand form written for exactly this — the same
            // call `AgendaAdminController` makes to decide whether the
            // editor exists at all, asked here so the button does not
            // offer a 404. `community` answers the same question for the
            // shoutbox desk (`ModerationController`). Event names the module, never its code
            // (ADR-0004); `ContentController` asks Platform the same way.
            'modules' => [
                'agenda' => $this->modules->isActiveForBrand('agenda', (string) $model->brand_id),
                'community' => $this->modules->isActiveForBrand('community', (string) $model->brand_id),
                // Staffing's roster (#130), same terms as the two above.
                'staffing' => $this->modules->isActiveForBrand('staffing', (string) $model->brand_id),
                // Sponsoring's event selection (event sponsors design §4),
                // same terms as the three above.
                'sponsoring' => $this->modules->isActiveForBrand('sponsoring', (string) $model->brand_id),
            ],
            // Links out of this page that a capability opens, asked by name
            // so the button is not an offer of a 403. Event names another
            // module's capability as a string, never its enum (ADR-0004),
            // the way `modules` above names modules, and asks the actor
            // (ADR-0015 R3): Admission's attendee list needs
            // `admission.check-in-attendees` (#329); the Einlass page (#328)
            // needs at least one capability of one of its tabs. It asks for
            // `admission.manage-checkpoints` (Devices, Checkpoints),
            // `admission.check-in-attendees` (Check-in) or
            // `admission.view-check-in-log` (Log), so the button never leads
            // to a 403.
            'can' => [
                'attendees' => $actor->can('admission.check-in-attendees'),
                'entrance' => $actor->can('admission.manage-checkpoints')
                    || $actor->can('admission.check-in-attendees')
                    || $actor->can('admission.view-check-in-log'),
                // The door cash desk (Kasse, #360, ADR-0018): Commerce's booking
                // capability, never the check-in one.
                'pos' => $actor->can('commerce.book-manual-payment'),
                // Event › Sponsors (event sponsors design §4).
                'sponsors' => $actor->can('sponsoring.select-event-sponsors'),
            ],
            'slots' => $this->slots->for('event.admin.dashboard')
                ->map(fn (array $entry): array => [
                    'module' => $entry['module'],
                    'component' => $entry['component'],
                    'props' => $entry['props'],
                ])
                ->all(),
        ]);
    }

    public function edit(string $event, MediaLibrary $library, ConsoleScope $scope, ActionDispatcher $dispatcher): Response
    {
        $model = $dispatcher
            ->query(EditableEventQuery::class, $scope->brandIds(), ['days', 'venues', 'brandVenues'])
            ->whereKey($event)
            ->firstOrFail();

        return Inertia::render('admin/events/Edit', [
            'event' => [
                'id' => $model->getKey(),
                'state' => $model->state->value,
                'brandId' => $model->brand_id,
                ...EventData::fromModel($model)->toArray(),
            ],
            // The banner picker's candidates (#292), through Platform's own
            // doorway rather than a MediaItem query of this module's.
            'media' => $library->pickableImages($model->brand_id),
            // The Query loaded these relations with BrandScope removed, which
            // hardens to zero rows on the admin host (.ai/rules).
            'days' => $model->days->map(fn (EventDay $day): array => [
                'date' => $day->date->toDateString(),
                'label' => $day->label,
                'day_ends_at' => $day->day_ends_at,
            ])->all(),
            'venues' => $model->venues->map(fn (Venue $venue): array => [
                'id' => $venue->getKey(),
                'name' => $venue->name,
                'city' => $venue->city,
                'isPrimary' => (bool) $venue->pivot?->getAttribute('is_primary'),
            ])->all(),
            'availableVenues' => $model->brandVenues->map(fn (Venue $venue): array => [
                'id' => $venue->getKey(),
                'name' => $venue->name,
                'city' => $venue->city,
            ])->all(),
        ]);
    }

    public function update(Request $request, string $event, ConsoleScope $scope, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $dispatcher->query(EventsAdminQuery::class, $scope->brandIds())->whereKey($event)->firstOrFail();

        // Both halves validate before anything is written; the Action then
        // saves details and days in one transaction (R20).
        $data = EventData::validateAndCreate($this->wallClockPayload($request));
        $days = $this->validatedDays($request);

        $dispatcher->dispatch(UpdateEventDetails::class, $model, $data, $days);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Event updated.')]);

        return to_route('admin.events.edit', $model->getKey());
    }

    /**
     * #404: the admin form speaks one format, the wall clock its date and time
     * fields produce, and refuses anything else rather than guessing at it
     * ("20.12.2026 6PM", "2026/20/12 18:00"). `EventData` stays lenient for the
     * token API, which sends ISO instants. A bare `H:i` gets its seconds
     * (`H:i:00`) before it reaches the Actions, because `UpdateEventDetails`
     * compares strings to decide an event was rescheduled.
     *
     * @return array<string, mixed>
     */
    private function wallClockPayload(Request $request): array
    {
        $wallClock = $request->validate([
            'startsAt' => ['required', 'date_format:Y-m-d H:i:s,Y-m-d H:i'],
            'endsAt' => ['required', 'date_format:Y-m-d H:i:s,Y-m-d H:i'],
        ]);

        return [
            ...$request->all(),
            ...array_map(
                fn (string $value): string => strlen($value) === 16 ? "{$value}:00" : $value,
                $wallClock,
            ),
        ];
    }

    /**
     * `day_ends_at` is `HH:MM` on a 24-hour clock, exactly what
     * `<input type="time">` submits (D-HUB-01); anything else is refused
     * here rather than stored and misread by the hub's clock.
     *
     * @return list<array{date: string, label: string|null, day_ends_at: string|null}>
     */
    private function validatedDays(Request $request): array
    {
        $validated = $request->validate([
            'days' => ['array'],
            'days.*.date' => ['required', 'date_format:Y-m-d'],
            'days.*.label' => ['nullable', 'string', 'max:255'],
            'days.*.day_ends_at' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ]);

        return array_values(array_map(
            fn (array $day): array => [
                'date' => $day['date'],
                'label' => $day['label'] ?? null,
                'day_ends_at' => $day['day_ends_at'] ?? null,
            ],
            $validated['days'] ?? [],
        ));
    }

    /**
     * The lifecycle transitions legal from the event's current state *and*
     * allowed to this user (addendum §5 #8): the Dashboard renders exactly
     * these as buttons, so the UI offers neither a transition the Actions
     * would refuse nor one the user's role would 403.
     *
     * @return list<string>
     */
    private function transitions(Event $event, ActionDispatcher $dispatcher): array
    {
        return array_values(array_filter(
            $this->legalTransitions($event),
            fn (string $transition): bool => $dispatcher->can(self::TRANSITION_ACTIONS[$transition], $event),
        ));
    }

    /**
     * @return list<string>
     */
    private function legalTransitions(Event $event): array
    {
        // D-EVT-17: an announced or published event whose end has passed can
        // be concluded in one step; before its end it cannot.
        $concludeOnceEnded = $event->hasEnded() ? ['conclude'] : [];

        return match ($event->state->value) {
            'draft' => ['announce', 'publish', 'cancel'],
            'announced' => ['publish', ...$concludeOnceEnded, 'cancel'],
            'published' => ['start', ...$concludeOnceEnded, 'unpublish', 'cancel'],
            'running' => ['undo-start', 'conclude', 'cancel'],
            'concluded', 'cancelled' => ['archive'],
            default => [],
        };
    }

    private function actor(Request $request): Actor
    {
        $user = $request->user() ?? throw new AuthenticationException;

        return Actor::fromPrincipal($user);
    }
}
