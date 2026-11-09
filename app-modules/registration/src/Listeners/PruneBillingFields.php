<?php

declare(strict_types=1);

namespace Konventix\Registration\Listeners;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Compliance\Events\RetentionPeriodElapsed;
use Konventix\Compliance\Retention\CountsRetention;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\WaitlistEntry;

/**
 * Registration discharging Compliance's retention rule for the billing
 * details a registrant or a waiting-list entry typed in (#699, D-CPL-01).
 *
 * The invoice carries its own snapshot of the billing party and is retained
 * under §147 AO from that snapshot (ADR-0031, ADR-0044); the copy on the
 * registration only exists so the settlement can be requested and the ticket
 * mail addressed. Once the event is over and the period has run out it has no
 * purpose left, and it must not inherit the ten-year floor of the invoice.
 * The registration itself, its type, state and the registrant link stay:
 * only the seven `billing_*` columns are cleared (the organisation name stays: it is not an invoice field).
 *
 * Event-scoped on purpose, like `PruneEntryConditionAssertions`: a signal
 * without an event id is ignored, and the update is scoped to that event's
 * rows, never to every row of the brand. Idempotent for the daily
 * re-emission: it only touches rows that still hold something.
 *
 * Off until an operator creates a rule for the category (Compliance console);
 * `compliance:retention-report` shows the counts first.
 *
 * Registered explicitly in `RegistrationServiceProvider` — modular event
 * discovery is off and must stay off (.ai/rules/listeners.md).
 */
final class PruneBillingFields implements CountsRetention
{
    public const string CATEGORY = 'registration.billing-fields';

    /** @var list<string> */
    private const array COLUMNS = [
        'billing_recipient_name',
        'billing_email',
        'billing_address_line',
        'billing_postal_code',
        'billing_city',
        'billing_country_code',
        'billing_vat_id',
    ];

    public function handle(RetentionPeriodElapsed $event): void
    {
        if ($event->dataCategory !== self::CATEGORY || $event->eventId === null) {
            return;
        }

        $clear = array_fill_keys(self::COLUMNS, null);

        $this->registrations($event)->update($clear);
        $this->waitlist($event)->update($clear);
    }

    /**
     * @return array<string, int>
     */
    public function countFor(RetentionPeriodElapsed $event): array
    {
        if ($event->dataCategory !== self::CATEGORY || $event->eventId === null) {
            return [];
        }

        $counts = [];

        foreach ([$this->registrations($event), $this->waitlist($event)] as $query) {
            foreach ($query->toBase()->selectRaw('brand_id, count(*) as n')->groupBy('brand_id')->pluck('n', 'brand_id') as $brandId => $n) {
                $counts[(string) $brandId] = ($counts[(string) $brandId] ?? 0) + (int) $n;
            }
        }

        return $counts;
    }

    /**
     * @return Builder<Registration>
     */
    private function registrations(RetentionPeriodElapsed $event): Builder
    {
        return $this->holdingSomething(Registration::withoutBrandScope()
            ->where('event_id', $event->eventId)
            ->when($event->brandId !== null, fn ($query) => $query->where('brand_id', $event->brandId)));
    }

    /**
     * @return Builder<WaitlistEntry>
     */
    private function waitlist(RetentionPeriodElapsed $event): Builder
    {
        return $this->holdingSomething(WaitlistEntry::withoutBrandScope()
            ->where('event_id', $event->eventId)
            ->when($event->brandId !== null, fn ($query) => $query->where('brand_id', $event->brandId)));
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function holdingSomething(Builder $query): Builder
    {
        return $query->where(function (Builder $any): void {
            foreach (self::COLUMNS as $column) {
                $any->orWhereNotNull($column);
            }
        });
    }
}
