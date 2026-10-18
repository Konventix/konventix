<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Konventix\Messaging\Sending\ResolveBrandTimezone;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * Operator console: per-event registration numbers (ADR-0029), consumed by
 * the `registration/EventStatsCard` component the Event admin dashboard
 * renders through its `event.admin.dashboard` UI slot. Event never queries
 * this module's models directly — it only knows the slot's component name
 * and the event ULID; this endpoint is how the card gets its own data.
 *
 * `Registration` and `RegistrationType` are brand-owned (ADR-0010); the admin
 * host hardens `BrandScope` to nothing (ADR-0029), so every query here uses
 * the explicit `withoutBrandScope()` escape hatch deliberately — the event
 * ULID in the route already implies which brand these rows belong to.
 *
 * `Quota` is looked up through the (also brand-owned) `registration_type_quota`
 * pivot with the plain query builder (`DB::table`) rather than an Eloquent
 * relation: eager-loading a relation re-triggers the related model's own
 * global scope on a fresh query, so `RegistrationType::withoutBrandScope()
 * ->with('quotas')` would still come back empty here — `withoutBrandScope()`
 * only strips the scope from the builder it is called on, not from queries
 * relations build internally.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class RegistrationStatsController
{
    /**
     * Statuses that still hold a quota slot — `SubmitRegistration` consumes
     * one unit per quota at submission time, `RejectRegistration` and
     * `CancelRegistration` release it (`ReleasesQuotas`). "Sold" in the
     * per-type table means "currently counts against quota".
     *
     * @var list<RegistrationStatus>
     */
    private const ACTIVE_STATUSES = [
        RegistrationStatus::Submitted,
        RegistrationStatus::Approved,
        RegistrationStatus::Confirmed,
    ];

    public function __construct(private readonly ResolveBrandTimezone $brandTimezone) {}

    public function __invoke(string $event): JsonResponse
    {
        Gate::authorize(Permission::ViewRegistrations->value);

        $registrations = Registration::withoutBrandScope()
            ->where('event_id', $event)
            ->get(['registration_type_id', 'status', 'quantity', 'confirmed_at']);

        $counts = collect(RegistrationStatus::cases())
            ->mapWithKeys(fn (RegistrationStatus $status): array => [
                $status->value => $registrations->where('status', $status)->count(),
            ]);

        $types = RegistrationType::withoutBrandScope()
            ->where('event_id', $event)
            ->orderBy('name')
            ->get(['id', 'name', 'visibility', 'sales_start', 'sales_end']);

        /** @var Collection<int, object{registration_type_id: string, quota_id: string}> $quotaLinks */
        $quotaLinks = DB::table('registration_type_quota')
            ->whereIn('registration_type_id', $types->pluck('id'))
            ->get(['registration_type_id', 'quota_id']);

        $quotas = Quota::withoutBrandScope()
            ->whereIn('id', $quotaLinks->pluck('quota_id')->unique())
            ->get(['id', 'capacity', 'consumed'])
            ->keyBy('id');

        // The event's brand, so the card's links never lean on the session
        // selection: the summary knows it, a type's own brand covers an event
        // whose summary has not arrived.
        $brandId = EventSummary::withoutBrandScope()->where('event_id', $event)->value('brand_id')
            ?? RegistrationType::withoutBrandScope()->where('event_id', $event)->value('brand_id');

        return response()->json([
            'brandId' => $brandId,
            'counts' => $counts,
            'salesCurve' => $this->salesCurve($event, $brandId, $registrations, $types),
            'types' => $types->map(fn (RegistrationType $type): array => $this->typeRow(
                $type,
                $registrations,
                $quotaLinks,
                $quotas,
            ))->values(),
        ]);
    }

    /**
     * @param  Collection<int, Registration>  $registrations
     * @param  Collection<int, object{registration_type_id: string, quota_id: string}>  $quotaLinks
     * @param  Collection<string, Quota>  $quotas
     * @return array{id: string, name: string, sold: int, capacity: int|null, remaining: int|null, offer: string, salesStart: string|null, editUrl: string}
     */
    private function typeRow(
        RegistrationType $type,
        Collection $registrations,
        Collection $quotaLinks,
        Collection $quotas,
    ): array {
        // Units, not rows: a registration of three tickets holds three
        // units of every quota it draws on (`ConsumesQuotas`).
        $sold = (int) $registrations
            ->where('registration_type_id', $type->id)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->sum('quantity');

        $typeQuotas = $quotaLinks
            ->where('registration_type_id', $type->id)
            ->map(fn (object $link): ?Quota => $quotas->get($link->quota_id))
            ->filter();

        // A registration consumes one unit in EVERY quota its type draws on
        // (`ConsumesQuotas`), so the quotas are conjunctive: the tightest
        // one is the ceiling and the least remaining is what is left. Summing
        // them (the old figure) double-counted a two-quota type. A type
        // referencing no quota at all sells without a ceiling — `null`
        // means "unlimited", not zero.
        $capacity = $typeQuotas->isEmpty() ? null : (int) $typeQuotas->min('capacity');
        $remaining = $typeQuotas->isEmpty()
            ? null
            : (int) $typeQuotas->min(fn (Quota $quota): int => $quota->remaining());

        return [
            'id' => $type->id,
            'name' => $type->name,
            'sold' => $sold,
            'capacity' => $capacity,
            'remaining' => $remaining,
            'offer' => $type->publicOfferStatus()->value,
            'salesStart' => $type->sales_start?->toIso8601String(),
            'editUrl' => route('admin.registration-types.edit', $type->id, absolute: false),
        ];
    }

    /**
     * Confirmed tickets per calendar day in the brand's timezone, with the
     * running total, from the day sales began (the earlier of the first
     * sales window opening and the first confirmation, never in the future)
     * to today or the event's last day, whichever comes first. Days without
     * a sale are present with zero so the line is continuous. Empty before
     * the first confirmed sale.
     *
     * @param  Collection<int, Registration>  $registrations
     * @param  Collection<int, RegistrationType>  $types
     * @return array{timezone: string, days: list<array{date: string, count: int, total: int}>}
     */
    private function salesCurve(string $event, ?string $brandId, Collection $registrations, Collection $types): array
    {
        $timezone = $brandId === null ? (string) config('app.timezone') : $this->brandTimezone->handle($brandId);

        $perDay = $registrations
            ->where('status', RegistrationStatus::Confirmed)
            ->filter(fn (Registration $registration): bool => $registration->confirmed_at !== null)
            ->groupBy(fn (Registration $registration): string => $registration->confirmed_at->copy()->setTimezone($timezone)->toDateString())
            ->map(fn (Collection $day): int => (int) $day->sum('quantity'));

        if ($perDay->isEmpty()) {
            return ['timezone' => $timezone, 'days' => []];
        }

        $today = CarbonImmutable::now($timezone)->startOfDay();
        $first = CarbonImmutable::parse((string) $perDay->keys()->sort()->first(), $timezone)->startOfDay();

        $opening = $types->pluck('sales_start')->filter()->min();
        if ($opening !== null) {
            $openingDay = CarbonImmutable::instance($opening)->setTimezone($timezone)->startOfDay();
            if ($openingDay->lessThan($first) && ! $openingDay->greaterThan($today)) {
                $first = $openingDay;
            }
        }

        $endsAt = EventSummary::withoutBrandScope()->where('event_id', $event)->value('ends_at');
        $last = $today;
        if ($endsAt !== null) {
            $eventEnd = CarbonImmutable::parse($endsAt)->setTimezone($timezone)->startOfDay();
            $last = $eventEnd->lessThan($today) ? $eventEnd : $today;
        }

        // Late confirmations after the event end still belong on the curve.
        $lastSale = CarbonImmutable::parse((string) $perDay->keys()->sort()->last(), $timezone)->startOfDay();
        if ($lastSale->greaterThan($last)) {
            $last = $lastSale;
        }

        $days = [];
        $total = 0;
        for ($day = $first; ! $day->greaterThan($last); $day = $day->addDay()) {
            $count = (int) ($perDay[$day->toDateString()] ?? 0);
            $total += $count;
            $days[] = ['date' => $day->toDateString(), 'count' => $count, 'total' => $total];
        }

        return ['timezone' => $timezone, 'days' => $days];
    }
}
