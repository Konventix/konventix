<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Illuminate\Support\Carbon;
use Konventix\Commerce\Actions\ReleaseArchivedDocuments;
use Konventix\Compliance\Events\RetentionPeriodElapsed;
use Konventix\Compliance\Retention\CountsRetention;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Commerce discharging a retention rule for archived invoice and credit-note
 * documents (#699, #39, #175): §147 AO's ten years from the end of the
 * calendar year of issue, which is not an event clock but a per-document one.
 *
 * The category rides the record-age clock only to be called daily; the
 * calendar-year arithmetic and the ten-year floor live in
 * `ReleaseArchivedDocuments`, so no rule an operator can type releases a
 * document early. The listener acts only when the operator has also switched
 * `commerce.invoice_release.enabled` on.
 *
 * `countFor` counts what the release *would* take whatever the switch says,
 * so the dry-run report shows the effect before the switch is turned.
 *
 * Registered explicitly in `CommerceServiceProvider` — modular event
 * discovery is off and must stay off (.ai/rules/listeners.md).
 */
final class ReleaseInvoiceDocuments implements CountsRetention
{
    public const string CATEGORY = 'commerce.invoice-documents';

    public function __construct(private readonly ActionDispatcher $dispatcher) {}

    public function handle(RetentionPeriodElapsed $event): void
    {
        if ($event->dataCategory !== self::CATEGORY || ! ReleaseArchivedDocuments::enabled()) {
            return;
        }

        $this->dispatcher
            ->as(Actor::system('commerce:invoice-release'))
            ->dispatch(ReleaseArchivedDocuments::class, Carbon::parse($event->cutoffAt));
    }

    /**
     * @return array<string, int>
     */
    public function countFor(RetentionPeriodElapsed $event): array
    {
        if ($event->dataCategory !== self::CATEGORY) {
            return [];
        }

        $cutoff = Carbon::parse($event->cutoffAt);
        $counts = [];

        foreach ([ReleaseArchivedDocuments::eligibleInvoices($cutoff), ReleaseArchivedDocuments::eligibleCreditNotes($cutoff)] as $query) {
            foreach ($query->toBase()->selectRaw('brand_id, count(*) as n')->groupBy('brand_id')->pluck('n', 'brand_id') as $brandId => $n) {
                $counts[(string) $brandId] = ($counts[(string) $brandId] ?? 0) + (int) $n;
            }
        }

        return $counts;
    }
}
