<?php

declare(strict_types=1);

namespace Konventix\Commerce\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;

/**
 * Reconciles the `Invoice`/`CreditNote` rows against the archive disk
 * (#167, ADR-0070). It is the step a restore runs last (`docs/restore.md`):
 * a recovered database can point at document paths a recovered Garage
 * bucket does not actually hold, and this is what proves — or disproves —
 * that the two came back together.
 *
 * Checks, never repairs: a missing document is reported, not re-rendered
 * (the archive is immutable, GoBD/ADR-0031) and an orphan file is reported,
 * not deleted. Every `Invoice`/`CreditNote` with a non-null `document_path`
 * is checked with `withoutBrandScope()`, the same escape hatch
 * `ReportInvoiceRetention` uses for a console command with no ambient
 * brand. Scheduled nowhere: this is a restore step and an on-demand
 * operator check, not a daily sweep.
 */
final class VerifyInvoiceDocuments extends Command
{
    protected $signature = 'commerce:verify-invoice-documents
        {--json : Machine-readable summary}';

    protected $description = 'Verify every archived invoice and credit note document still exists on disk (Commerce, #167).';

    public function handle(): int
    {
        $disk = (string) config('filesystems.invoices_disk', 'invoices');
        $storage = Storage::disk($disk);

        /** @var list<array{type: string, number: string, path: string}> $documents */
        $documents = [];

        foreach (Invoice::withoutBrandScope()->whereNotNull('document_path')->get() as $invoice) {
            $documents[] = [
                'type' => 'invoice',
                'number' => $invoice->invoice_number,
                'path' => (string) $invoice->document_path,
            ];
        }

        foreach (CreditNote::withoutBrandScope()->whereNotNull('document_path')->get() as $creditNote) {
            $documents[] = [
                'type' => 'credit note',
                'number' => $creditNote->credit_note_number,
                'path' => (string) $creditNote->document_path,
            ];
        }

        /** @var list<array{type: string, number: string, path: string}> $missing */
        $missing = [];

        foreach ($documents as $document) {
            if (! $storage->exists($document['path'])) {
                $missing[] = $document;
            }
        }

        // The path shape is brand/year/number.pdf at the disk's own root
        // (GenerateInvoiceDocument.php), so the whole disk is the prefix
        // the documents use — there is no separate subdirectory to scope to.
        $referencedPaths = array_column($documents, 'path');
        $orphans = array_values(array_diff($storage->allFiles(), $referencedPaths));

        $checked = count($documents);
        $missingCount = count($missing);
        $orphanCount = count($orphans);

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'checked' => $checked,
                'missing' => $missingCount,
                'orphans' => $orphanCount,
                'missing_documents' => $missing,
                'orphan_files' => $orphans,
            ], JSON_THROW_ON_ERROR));
        } else {
            $this->components->info(sprintf(
                'Invoice document verification: %d checked, %d missing, %d orphan file(s).',
                $checked,
                $missingCount,
                $orphanCount,
            ));

            foreach ($missing as $document) {
                $this->components->error(sprintf('Missing %s %s: %s', $document['type'], $document['number'], $document['path']));
            }

            foreach ($orphans as $path) {
                $this->components->warn('Orphan file, no invoice or credit note references it: '.$path);
            }
        }

        $context = ['checked' => $checked, 'missing' => $missingCount, 'orphans' => $orphanCount];

        if ($missingCount > 0) {
            Log::error('Invoice document verification found missing document(s).', $context + [
                'missing_paths' => array_column($missing, 'path'),
            ]);

            return self::FAILURE;
        }

        Log::info('Invoice document verification passed.', $context);

        return self::SUCCESS;
    }
}
