<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * #699: release the archived PDF of an invoice or credit note whose statutory
 * retention has run out, and nothing else.
 *
 * **When a document is eligible.** §147 AO's ten years run from the end of the
 * calendar year of issue (ADR-0031, `ReportInvoiceRetention`): a document
 * issued any time in 2026 is kept until 2036-12-31 and is eligible from
 * 2037-01-01. Deleting early is unrecoverable, so a document must satisfy both
 * what the retention rule says and the statutory floor: a rule that names
 * twelve months still releases nothing younger than ten years, and a rule that
 * names fifteen years holds back what the law would allow to go.
 *
 * **What is released.** The file on the archive disk, and with it
 * `document_path` and `document_disk`; `document_released_at` is stamped so the
 * generation job never mistakes the row for one still to be rendered. The row
 * itself, its number, its amounts, its seller and the `document_sha256` stay:
 * they are the book entry and the proof of what was released. Whether the
 * billing-party snapshot on the row may follow is an open question, see
 * docs/data-retention.md.
 *
 * **Off unless switched on**: `commerce.invoice_release.enabled` (default
 * false) and a retention rule for `commerce.invoice-documents` must both exist.
 * Without the switch this returns 0 and touches nothing.
 *
 * Every release is audited with number, issue date and sha256 and no personal
 * data. The file goes first and the row second, so a crash in between leaves a
 * pointer to a missing file that the next run finishes, never a row that says
 * "released" over a file that is still there.
 */
final class ReleaseArchivedDocuments implements AuthorizesRows, AuthorizingAction
{
    public const string AUDIT_ACTION = 'commerce.invoice-document.released';

    /** §147 AO, counted from the end of the calendar year of issue. */
    public const int RETENTION_YEARS = 10;

    public function __construct(private readonly AuditRecorder $auditRecorder) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageProducts;
    }

    /**
     * A sweep over every brand that deletes files: only the scheduler's
     * retention signal runs it.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    public static function enabled(): bool
    {
        return (bool) config('commerce.invoice_release.enabled', false);
    }

    /**
     * Documents issued before this instant have run out their ten years. Both
     * the signal's own cutoff and the statutory floor must hold, so the
     * earlier of the two thresholds, each as the start of a calendar year: "end of the year of issue is before the cutoff" and
     * "issued before the start of the cutoff's year" are the same condition.
     */
    public static function issuedBefore(Carbon $signalCutoff): CarbonInterface
    {
        $floor = now()->subYears(self::RETENTION_YEARS)->startOfYear();
        $asked = $signalCutoff->copy()->startOfYear();

        return $asked->lessThan($floor) ? $asked : $floor;
    }

    /**
     * @return Builder<Invoice>
     */
    public static function eligibleInvoices(Carbon $signalCutoff): Builder
    {
        return Invoice::withoutBrandScope()
            ->whereNotNull('document_path')
            ->whereNull('document_released_at')
            ->where('issued_on', '<', self::issuedBefore($signalCutoff));
    }

    /**
     * @return Builder<CreditNote>
     */
    public static function eligibleCreditNotes(Carbon $signalCutoff): Builder
    {
        return CreditNote::withoutBrandScope()
            ->whereNotNull('document_path')
            ->whereNull('document_released_at')
            ->where('issued_on', '<', self::issuedBefore($signalCutoff));
    }

    /**
     * @return int the number of documents released
     */
    public function handle(Carbon $signalCutoff): int
    {
        if (! self::enabled()) {
            return 0;
        }

        $released = 0;

        foreach (self::eligibleInvoices($signalCutoff)->orderBy('id')->cursor() as $invoice) {
            $released += $this->release($invoice, (string) $invoice->invoice_number, 'invoice', $signalCutoff);
        }

        foreach (self::eligibleCreditNotes($signalCutoff)->orderBy('id')->cursor() as $creditNote) {
            $released += $this->release($creditNote, (string) $creditNote->credit_note_number, 'credit_note', $signalCutoff);
        }

        return $released;
    }

    private function release(Invoice|CreditNote $document, string $number, string $kind, Carbon $signalCutoff): int
    {
        // Asked again on the row itself: the cutoff is the whole safeguard.
        if ($document->document_path === null
            || $document->document_released_at !== null
            || ! $document->issued_on->lessThan(self::issuedBefore($signalCutoff))) {
            return 0;
        }

        $disk = (string) $document->document_disk;
        $path = (string) $document->document_path;

        if (! Storage::disk($disk)->delete($path)) {
            Log::warning('An archived document past its retention could not be deleted; it was not released (#699).', [
                'kind' => $kind,
                'id' => $document->getKey(),
                'number' => $number,
            ]);

            return 0;
        }

        $document->forceFill([
            'document_path' => null,
            'document_disk' => null,
            'document_released_at' => now(),
        ])->save();

        $this->auditRecorder->record(
            action: self::AUDIT_ACTION,
            subjectId: (string) $document->getKey(),
            brandId: (string) $document->brand_id,
            context: [
                'kind' => $kind,
                'number' => $number,
                'issued_on' => $document->issued_on->toDateString(),
                'document_sha256' => $document->document_sha256,
                'disk' => $disk,
            ],
        );

        return 1;
    }
}
