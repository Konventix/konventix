<?php

declare(strict_types=1);

namespace Konventix\Registration\Stats;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Brands\BrandTimezones;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * One event's registration figures (ADR-0029, #92): status counts, the
 * per-type sold-against-capacity rows and the sales curve. Shared by
 * `RegistrationStatsController` (the event dashboard's card) and the console
 * dashboard's tickets card (addendum §4), so both say the same thing.
 *
 * The registrations come in as the builder `EventRegistrationStatsQuery`
 * returned: the capability has been checked and the rows narrowed to the
 * console scope there. The types, the type↔quota pivot, the quotas and the
 * event summary hang off the event and are read here with
 * `withoutBrandScope()` — which narrows a brand user's request by itself
 * (#163) — exactly as the controller read them. The pivot is read with
 * `DB::table`: eager-loading `quotas` would re-apply `BrandScope` on the
 * related model and read nothing on the admin host (.ai/rules).
 *
 * A row ticket type (#611, D-REG-28) counts its sold units in seats — the
 * `quota_units` its registrations hold — and adds `row`: its rows, people
 * and seats ("1 row · 6 people · 10 seats"). People are the type's
 * admissions per row, the attendance figure; the bar stays in seats.
 *
 * @phpstan-type TypeRow array{id: string, name: string, sold: int, capacity: int|null, remaining: int|null, offer: string, salesStart: string|null, editUrl: string, row: array{rows: int, people: int, seats: int}|null}
 */
final readonly class EventRegistrationStats
{
    /**
     * Statuses that still hold a quota slot — `SubmitRegistration` consumes
     * one unit per quota at submission time, `RejectRegistration` and
     * `CancelRegistration` release it (`ReleasesQuotas`). "Sold" in the
     * per-type rows means "currently counts against quota".
     *
     * @var list<RegistrationStatus>
     */
    public const array ACTIVE_STATUSES = [
        RegistrationStatus::Submitted,
        RegistrationStatus::Approved,
        RegistrationStatus::Confirmed,
    ];

    public function __construct(private BrandTimezones $timezones) {}

    /**
     * The stats endpoint's whole answer.
     *
     * @param  Builder<Registration>  $registrations
     * @return array{brandId: string|null, counts: array<string, int>, salesCurve: array{timezone: string, days: list<array{date: string, count: int, total: int}>}, types: list<TypeRow>}
     */
    public function forEvent(Builder $registrations, string $eventId): array
    {
        $rows = $this->rows($registrations);
        $types = $this->typesOf($eventId);
        $brandId = $this->brandOf($eventId);

        return [
            'brandId' => $brandId,
            'counts' => $this->counts($rows),
            'salesCurve' => $this->salesCurve($eventId, $brandId, $rows, $types),
            'types' => $this->typeRows($rows, $types),
        ];
    }

    /**
     * Only the per-type rows — what the tickets card draws as a progress
     * list. No event-wide total: shared quotas would be counted twice.
     *
     * @param  Builder<Registration>  $registrations
     * @return list<TypeRow>
     */
    public function ticketTypes(Builder $registrations, string $eventId): array
    {
        return $this->typeRows($this->rows($registrations), $this->typesOf($eventId));
    }

    /**
     * @param  Builder<Registration>  $registrations
     * @return Collection<int, Registration>
     */
    private function rows(Builder $registrations): Collection
    {
        // The crew list's free seats are nobody's sale (#803): out of the figures.
        return (clone $registrations)
            ->whereNotIn('registration_type_id', RegistrationType::withoutBrandScope()->whereNotNull('crew_seat_resource_type_id')->select('id'))
            ->get(['registration_type_id', 'status', 'quantity', 'quota_units', 'confirmed_at']);
    }

    /**
     * @return Collection<int, RegistrationType>
     */
    private function typesOf(string $eventId): Collection
    {
        return RegistrationType::withoutBrandScope()
            ->where('event_id', $eventId)
            ->whereNull('crew_seat_resource_type_id')
            ->orderBy('name')
            ->get(['id', 'name', 'visibility', 'sales_start', 'sales_end', 'grants']);
    }

    /**
     * The event's brand, so the card's links never lean on the session
     * selection: the summary knows it, a type's own brand covers an event
     * whose summary has not arrived.
     */
    private function brandOf(string $eventId): ?string
    {
        $brandId = EventSummary::withoutBrandScope()->where('event_id', $eventId)->value('brand_id')
            ?? RegistrationType::withoutBrandScope()->where('event_id', $eventId)->value('brand_id');

        return is_string($brandId) ? $brandId : null;
    }

    /**
     * @param  Collection<int, Registration>  $rows
     * @return array<string, int>
     */
    private function counts(Collection $rows): array
    {
        $counts = [];

        foreach (RegistrationStatus::cases() as $status) {
            $counts[$status->value] = $rows->where('status', $status)->count();
        }

        return $counts;
    }

    /**
     * @param  Collection<int, Registration>  $rows
     * @param  Collection<int, RegistrationType>  $types
     * @return list<TypeRow>
     */
    private function typeRows(Collection $rows, Collection $types): array
    {
        /** @var Collection<int, object{registration_type_id: string, quota_id: string}> $quotaLinks */
        $quotaLinks = DB::table('registration_type_quota')
            ->whereIn('registration_type_id', $types->pluck('id'))
            ->get(['registration_type_id', 'quota_id']);

        $quotas = Quota::withoutBrandScope()
            ->whereIn('id', $quotaLinks->pluck('quota_id')->unique())
            ->get(['id', 'capacity', 'consumed'])
            ->keyBy('id');

        return array_values($types
            ->map(fn (RegistrationType $type): array => $this->typeRow($type, $rows, $quotaLinks, $quotas))
            ->all());
    }

    /**
     * @param  Collection<int, Registration>  $rows
     * @param  Collection<int, object{registration_type_id: string, quota_id: string}>  $quotaLinks
     * @param  Collection<string, Quota>  $quotas
     * @return TypeRow
     */
    private function typeRow(RegistrationType $type, Collection $rows, Collection $quotaLinks, Collection $quotas): array
    {
        // Units, not rows: a registration of three tickets holds three
        // units of every quota it draws on (`ConsumesQuotas`), a row ticket
        // its row's seats (`quotaUnits()`, D-REG-28).
        $active = $rows
            ->where('registration_type_id', $type->id)
            ->whereIn('status', self::ACTIVE_STATUSES);

        $sold = (int) $active->sum(fn (Registration $registration): int => $registration->quotaUnits());

        $typeQuotas = $quotaLinks
            ->where('registration_type_id', $type->id)
            ->map(fn (object $link): ?Quota => $quotas->get($link->quota_id))
            ->filter();

        // A registration consumes one unit in EVERY quota its type draws on
        // (`ConsumesQuotas`), so the quotas are conjunctive: the tightest
        // one is the ceiling and the least remaining is what is left. A type
        // referencing no quota sells without a ceiling — `null` means
        // "unlimited", not zero.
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
            'row' => $type->isRowTicket() ? [
                'rows' => $active->count(),
                'people' => (int) $active->sum(fn (Registration $registration): int => $registration->quantity * $type->admissionsPerUnit()),
                'seats' => $sold,
            ] : null,
        ];
    }

    /**
     * Confirmed tickets per calendar day in the brand's time zone, with the
     * running total, from the day sales began (the earlier of the first
     * sales window opening and the first confirmation, never in the future)
     * to today or the event's last day, whichever comes first. Days without
     * a sale are present with zero so the line is continuous. Empty before
     * the first confirmed sale.
     *
     * @param  Collection<int, Registration>  $rows
     * @param  Collection<int, RegistrationType>  $types
     * @return array{timezone: string, days: list<array{date: string, count: int, total: int}>}
     */
    private function salesCurve(string $eventId, ?string $brandId, Collection $rows, Collection $types): array
    {
        $timezone = $brandId === null ? (string) config('app.timezone') : $this->timezones->for($brandId);

        $perDay = $rows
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

        $endsAt = EventSummary::withoutBrandScope()->where('event_id', $eventId)->value('ends_at');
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
