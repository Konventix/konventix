<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\ReleaseArchivedDocuments;
use Konventix\Commerce\Documents\InvoiceDocumentRenderer;
use Konventix\Commerce\Jobs\GenerateInvoiceDocument;
use Konventix\Commerce\Listeners\ReleaseInvoiceDocuments;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Compliance\Events\RetentionPeriodElapsed;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Compliance\Retention\RetentionCategoryRegistry;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * #699: archived invoice documents are released only after §147 AO's ten
 * years from the end of the calendar year of issue, only when switched on,
 * and the row stays.
 */
function archivedInvoice(string $issuedOn, string $number): Invoice
{
    Storage::disk('invoices')->put("t/{$number}.pdf", 'pdf-'.$number);

    return Invoice::factory()->create([
        'invoice_number' => $number,
        'issued_on' => $issuedOn,
    ])->forceFill([
        'document_path' => "t/{$number}.pdf",
        'document_disk' => 'invoices',
        'document_sha256' => hash('sha256', 'pdf-'.$number),
        'document_generated_at' => now(),
    ]);
}

function invoiceReleaseSignal(?string $cutoff = null): RetentionPeriodElapsed
{
    return new RetentionPeriodElapsed(
        ruleId: (string) Str::ulid(),
        brandId: null,
        dataCategory: ReleaseInvoiceDocuments::CATEGORY,
        // Deliberately short: a rule of twelve months must not release anything young.
        cutoffAt: $cutoff ?? now()->subMonths(12)->toIso8601String(),
    );
}

beforeEach(function (): void {
    Storage::fake('invoices');
    $this->withBrand();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('does nothing while the switch is off, whatever the rule says', function (): void {
    Carbon::setTestNow('2037-03-01 10:00:00');
    $invoice = archivedInvoice('2026-05-01', 'OFF-1');
    $invoice->save();

    expect(Config::get('commerce.invoice_release.enabled'))->toBeFalse();

    app(ReleaseInvoiceDocuments::class)->handle(invoiceReleaseSignal());

    expect($invoice->refresh()->document_path)->not->toBeNull()
        ->and($invoice->document_released_at)->toBeNull();
    Storage::disk('invoices')->assertExists('t/OFF-1.pdf');
});

it('releases only what ten full calendar years have passed, to the day', function (): void {
    Config::set('commerce.invoice_release.enabled', true);

    $last = archivedInvoice('2026-12-31', 'GOES-1');
    $last->save();
    $next = archivedInvoice('2027-01-01', 'STAYS-1');
    $next->save();

    // 2036-12-31: a document issued on 2026-12-31 is still retained.
    Carbon::setTestNow('2036-12-31 23:00:00');
    app(ReleaseInvoiceDocuments::class)->handle(invoiceReleaseSignal());
    expect($last->refresh()->document_path)->not->toBeNull();

    // 2037-01-01: 2026's documents are out of retention, 2027's are not.
    Carbon::setTestNow('2037-01-01 01:00:00');
    app(ReleaseInvoiceDocuments::class)->handle(invoiceReleaseSignal());

    $last->refresh();
    expect($last->document_path)->toBeNull()
        ->and($last->document_disk)->toBeNull()
        ->and($last->document_released_at)->not->toBeNull()
        ->and($last->document_sha256)->not->toBeNull()
        // The row, its number and amounts stay.
        ->and($last->invoice_number)->toBe('GOES-1')
        ->and($last->total_gross)->toBe('35.70');
    Storage::disk('invoices')->assertMissing('t/GOES-1.pdf');

    expect($next->refresh()->document_path)->not->toBeNull();
    Storage::disk('invoices')->assertExists('t/STAYS-1.pdf');
});

it('never goes below the ten years, even for a rule of one month', function (): void {
    Config::set('commerce.invoice_release.enabled', true);
    Carbon::setTestNow('2030-06-01 10:00:00');

    $invoice = archivedInvoice('2015-02-01', 'OLD-1');
    $invoice->save();
    $young = archivedInvoice('2020-02-01', 'YOUNG-1');
    $young->save();

    app(ReleaseInvoiceDocuments::class)->handle(invoiceReleaseSignal(now()->subMonth()->toIso8601String()));

    expect($invoice->refresh()->document_released_at)->not->toBeNull()
        ->and($young->refresh()->document_released_at)->toBeNull();
});

it('holds back what a longer rule asks to keep', function (): void {
    Config::set('commerce.invoice_release.enabled', true);
    Carbon::setTestNow('2037-03-01 10:00:00');

    $invoice = archivedInvoice('2026-05-01', 'LONG-1');
    $invoice->save();

    // A rule of fifteen years: cutoff 2022, so nothing from 2026 goes.
    app(ReleaseInvoiceDocuments::class)->handle(invoiceReleaseSignal(now()->subYears(15)->toIso8601String()));

    expect($invoice->refresh()->document_released_at)->toBeNull();
});

it('releases credit notes by their own issue date and audits each release', function (): void {
    Config::set('commerce.invoice_release.enabled', true);
    Carbon::setTestNow('2037-03-01 10:00:00');

    Storage::disk('invoices')->put('t/GS-1.pdf', 'pdf');
    $note = CreditNote::factory()->create(['credit_note_number' => 'GS-1', 'issued_on' => '2026-03-01']);
    $note->forceFill(['document_path' => 't/GS-1.pdf', 'document_disk' => 'invoices', 'document_sha256' => hash('sha256', 'pdf')])->save();

    app(ReleaseInvoiceDocuments::class)->handle(invoiceReleaseSignal());

    expect($note->refresh()->document_path)->toBeNull()
        ->and($note->document_released_at)->not->toBeNull();

    $entry = AuditLogEntry::query()->where('action', ReleaseArchivedDocuments::AUDIT_ACTION)->firstOrFail();
    expect($entry->context['number'])->toBe('GS-1')
        ->and($entry->context['document_sha256'])->toBe(hash('sha256', 'pdf'))
        ->and(json_encode($entry->context))->not->toContain('@');
});

it('is idempotent for the daily re-emission', function (): void {
    Config::set('commerce.invoice_release.enabled', true);
    Carbon::setTestNow('2037-03-01 10:00:00');

    archivedInvoice('2026-05-01', 'TWICE-1')->save();

    app(ReleaseInvoiceDocuments::class)->handle(invoiceReleaseSignal());
    app(ReleaseInvoiceDocuments::class)->handle(invoiceReleaseSignal());

    expect(AuditLogEntry::query()->where('action', ReleaseArchivedDocuments::AUDIT_ACTION)->count())->toBe(1);
});

it('never renders a released document again', function (): void {
    $invoice = Invoice::factory()->create();
    $invoice->forceFill(['document_released_at' => now()])->save();

    (new GenerateInvoiceDocument($invoice->id, $invoice->brand_id))
        ->handle(app(InvoiceDocumentRenderer::class), app(ActionDispatcher::class));

    expect(Storage::disk('invoices')->allFiles())->toBe([]);
    expect($invoice->refresh()->document_path)->toBeNull();
});

it('counts what it would release whatever the switch says, per brand, and deletes nothing', function (): void {
    Carbon::setTestNow('2037-03-01 10:00:00');
    $invoice = archivedInvoice('2026-05-01', 'COUNT-1');
    $invoice->save();

    $counts = app(ReleaseInvoiceDocuments::class)->countFor(invoiceReleaseSignal());

    expect($counts)->toBe([(string) $invoice->brand_id => 1]);
    Storage::disk('invoices')->assertExists('t/COUNT-1.pdf');
});

it('registers the category with the ten-year proposal', function (): void {
    $registry = app(RetentionCategoryRegistry::class);

    expect($registry->has(ReleaseInvoiceDocuments::CATEGORY))->toBeTrue()
        ->and($registry->proposedMonthsOf(ReleaseInvoiceDocuments::CATEGORY))->toBe(120);
});
