<?php

declare(strict_types=1);

use horstoeko\zugferd\ZugferdDocumentPdfReader;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\IssueCreditNote;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\CreditNoteLineSelectionData;
use Konventix\Commerce\Documents\CreditNoteDocumentRenderer;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Enums\TaxClass;
use Konventix\Commerce\Jobs\GenerateCreditNoteDocument;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Mail\TemplatedMail;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\OperatorDateTimeFormat;
use Spatie\Permission\PermissionRegistrar;

/**
 * The Gutschrift PDF and mail (ADR-0048 point 2, Task 3) — mirrors
 * `InvoiceDocumentTest`/`InvoiceMailTest` exactly: a credit note gets a
 * document and a mail, like an invoice.
 *
 * Helper names prefixed `creditNoteDoc*`: Pest helpers are process-global
 * across every module's test files in one run (.ai/rules/tests.md).
 */
function creditNoteDocOrder(): Order
{
    $order = Order::factory()->paid()->create([
        'total_net' => '100.00',
        'total_tax' => '19.00',
        'total_gross' => '119.00',
    ]);

    OrderLine::factory()->forOrder($order)->create([
        'label' => 'Rush Shirt',
        'unit_amount_net' => '100.00',
        'tax_rate' => '19.00',
        'line_net' => '100.00',
        'line_tax' => '19.00',
        'line_gross' => '119.00',
    ]);

    return $order;
}

function creditNoteDocInvoice(Order $order, ?BillingPartyData $billingParty = null): Invoice
{
    return Invoice::factory()->create([
        'order_id' => $order->id,
        'total_net' => $order->total_net,
        'total_tax' => $order->total_tax,
        'total_gross' => $order->total_gross,
        ...($billingParty !== null ? ['billing_party' => $billingParty] : []),
    ]);
}

function creditNoteDocNote(
    Order $order,
    ?BillingPartyData $billingParty = null,
    string $reasonCode = IssueCreditNote::REASON_REFUND,
): CreditNote {
    creditNoteDocInvoice($order, $billingParty);

    return app(IssueCreditNote::class)->handle($order, $reasonCode);
}

it('renders, archives and seals a hybrid ZUGFeRD credit note document exactly once', function (): void {
    $brand = $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    $note = creditNoteDocNote(creditNoteDocOrder());

    $job = new GenerateCreditNoteDocument($note->id, $brand->id);
    $job->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    $note->refresh();

    $expectedPath = sprintf('%s/%s/%s.pdf', $brand->id, $note->issued_on->format('Y'), $note->credit_note_number);

    expect($note->document_path)->toBe($expectedPath)
        ->and($note->document_disk)->toBe('invoices')
        ->and($note->document_generated_at)->not->toBeNull();

    Storage::disk('invoices')->assertExists($expectedPath);

    $bytes = Storage::disk('invoices')->get($expectedPath);

    expect(hash('sha256', $bytes))->toBe($note->document_sha256)
        ->and(str_starts_with($bytes, '%PDF'))->toBeTrue()
        ->and(str_contains($bytes, 'factur-x.xml'))->toBeTrue();

    // Replay must not rewrite the archived document (GoBD).
    $sealedHash = $note->document_sha256;
    $job->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    expect($note->refresh()->document_sha256)->toBe($sealedHash);
});

it('codes the document as a credit note referencing the invoice it corrects, with a matching grand total', function (): void {
    $brand = $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    $order = creditNoteDocOrder();
    $invoice = creditNoteDocInvoice($order);
    $note = app(IssueCreditNote::class)->handle($order, IssueCreditNote::REASON_REFUND);

    (new GenerateCreditNoteDocument($note->id, $brand->id))
        ->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    $bytes = Storage::disk('invoices')->get($note->refresh()->document_path);
    $reader = ZugferdDocumentPdfReader::readAndGuessFromContent($bytes);

    $reader->getDocumentInformation($documentNo, $documentTypeCode, $documentDate, $currency, $taxCurrency, $name, $language, $period);

    expect($documentNo)->toBe($note->credit_note_number)
        // UNTDID 1001 "381" — credit note (ZugferdInvoiceType::CREDITNOTE).
        ->and($documentTypeCode)->toBe('381');

    $reader->getDocumentSummation($grandTotal, $duePayable, $lineTotal, $charge, $allowance, $taxBasis, $tax, $rounding, $totalPrepaid);

    expect($grandTotal)->toEqualWithDelta((float) $note->total_gross, 0.001)
        ->and($duePayable)->toEqualWithDelta(0.0, 0.001)
        // BR-CO-16: DuePayable = GrandTotal - TotalPrepaid.
        ->and($totalPrepaid)->toEqualWithDelta((float) $note->total_gross, 0.001);

    expect($reader->firstDocumentInvoiceReferencedDocument())->toBeTrue();

    $reader->getDocumentInvoiceReferencedDocument($issuerAssignedId, $typeCode, $issueDate);

    expect($issuerAssignedId)->toBe($invoice->invoice_number);
});

it('renders no invoice reference when the credit note carries none', function (): void {
    $brand = $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    $order = creditNoteDocOrder();
    $invoice = creditNoteDocInvoice($order);

    $note = CreditNote::factory()->create([
        'order_id' => $order->id,
        'invoice_id' => null,
        'billing_party' => $invoice->billing_party,
        'seller' => $invoice->seller,
        'total_net' => '100.00',
        'total_tax' => '19.00',
        'total_gross' => '119.00',
    ]);

    (new GenerateCreditNoteDocument($note->id, $brand->id))
        ->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    $bytes = Storage::disk('invoices')->get($note->refresh()->document_path);
    $reader = ZugferdDocumentPdfReader::readAndGuessFromContent($bytes);

    expect($reader->firstDocumentInvoiceReferencedDocument())->toBeFalse();
});

it('mails the sealed credit note once, with the attachment and the Erstattung wording', function (): void {
    $brand = $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    $note = creditNoteDocNote(creditNoteDocOrder(), billingParty: new BillingPartyData(
        organizationName: 'Musterfirma GmbH',
        recipientName: 'Erika Musterfrau',
        email: 'rechnung@musterfirma.example',
        addressLine: 'Musterstraße 1',
        postalCode: '18439',
        city: 'Stralsund',
        countryCode: 'DE',
        vatId: null,
    ));

    $job = new GenerateCreditNoteDocument($note->id, $brand->id);
    $job->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    expect($note->refresh()->document_path)->not->toBeNull();

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail) use ($note): bool {
        $attachments = $mail->attachments();

        expect($mail->hasTo('rechnung@musterfirma.example'))->toBeTrue()
            ->and($mail->envelope()->subject)->toContain($note->credit_note_number)
            ->and($attachments)->toHaveCount(1)
            ->and($attachments[0]->as)->toBe($note->credit_note_number.'.pdf');

        $mail->assertSeeInHtml('Erstattung');
        // The refund-specific sentence — guarded on `reasonLabelDe`, not a
        // raw reason code, in the template (registerMessageTemplates()).
        $mail->assertSeeInHtml('ursprünglichen Zahlungsweg');

        return true;
    });

    // Replay must not double-send.
    $job->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    Mail::assertSentCount(1);
});

it('mails the Umbuchung wording for a transfer credit note, without the refund-payment-method sentence', function (): void {
    $brand = $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    $note = creditNoteDocNote(
        creditNoteDocOrder(),
        billingParty: new BillingPartyData(
            organizationName: 'Musterfirma GmbH',
            recipientName: 'Erika Musterfrau',
            email: 'rechnung@musterfirma.example',
            addressLine: 'Musterstraße 1',
            postalCode: '18439',
            city: 'Stralsund',
            countryCode: 'DE',
            vatId: null,
        ),
        reasonCode: IssueCreditNote::REASON_TRANSFER,
    );

    (new GenerateCreditNoteDocument($note->id, $brand->id))
        ->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail) use ($note): bool {
        if (! str_contains($mail->envelope()->subject, $note->credit_note_number)) {
            return false;
        }

        $mail->assertSeeInHtml('Umbuchung');
        $mail->assertDontSeeInHtml('Erstattung');
        $mail->assertDontSeeInHtml('ursprünglichen Zahlungsweg');

        return true;
    });
});

/**
 * ADR-0057 point 4: the deadline sweep issues a cancellation credit note,
 * not a refund one — the receivable was never returned, the sale was
 * undone. The mail must say so in both languages rather than defaulting to
 * "Erstattung"/"Refund", and the refund-specific "original payment method"
 * sentence must not appear (`reasonLabelDe`/`En` guard it, and cancellation
 * is neither of the two strings that unlock it).
 */
it('mails the Stornierung wording for a cancellation credit note, without the refund-payment-method sentence', function (): void {
    $brand = $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    $note = creditNoteDocNote(
        creditNoteDocOrder(),
        billingParty: new BillingPartyData(
            organizationName: 'Musterfirma GmbH',
            recipientName: 'Erika Musterfrau',
            email: 'rechnung@musterfirma.example',
            addressLine: 'Musterstraße 1',
            postalCode: '18439',
            city: 'Stralsund',
            countryCode: 'DE',
            vatId: null,
        ),
        reasonCode: IssueCreditNote::REASON_CANCELLATION,
    );

    (new GenerateCreditNoteDocument($note->id, $brand->id))
        ->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail) use ($note): bool {
        if (! str_contains($mail->envelope()->subject, $note->credit_note_number)) {
            return false;
        }

        $mail->assertSeeInHtml('Stornierung');
        $mail->assertDontSeeInHtml('Erstattung');
        $mail->assertDontSeeInHtml('Umbuchung');
        $mail->assertDontSeeInHtml('ursprünglichen Zahlungsweg');

        return true;
    });
});

it('skips the credit note mail without failing when the billing party has no email', function (): void {
    $brand = $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    $note = creditNoteDocNote(creditNoteDocOrder(), billingParty: new BillingPartyData(
        organizationName: 'Musterfirma GmbH',
        recipientName: 'Erika Musterfrau',
        email: null,
        addressLine: 'Musterstraße 1',
        postalCode: '18439',
        city: 'Stralsund',
        countryCode: 'DE',
        vatId: null,
    ));

    (new GenerateCreditNoteDocument($note->id, $brand->id))
        ->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    expect($note->refresh()->document_path)->not->toBeNull();
    Mail::assertNothingSent();
});

it('lets the owning payer download their credit note document via the signed route', function (): void {
    $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    $payer = User::factory()->create();
    $order = creditNoteDocOrder();
    $order->forceFill(['payer_user_id' => $payer->getKey()])->save();

    $note = creditNoteDocNote($order);
    (new GenerateCreditNoteDocument($note->id, $order->brand_id))
        ->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    $url = URL::temporarySignedRoute(
        'commerce.my.credit-note.document',
        now()->addMinutes(30),
        ['creditNote' => $note->refresh()->getKey()],
        absolute: false,
    );

    $this->actingAs($payer)
        ->get($url)
        ->assertOk()
        ->assertHeader('content-disposition', 'attachment; filename='.$note->credit_note_number.'.pdf');
});

it('404s another user who follows a valid signed credit note link that is not theirs', function (): void {
    $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    $payer = User::factory()->create();
    $stranger = User::factory()->create();
    $order = creditNoteDocOrder();
    $order->forceFill(['payer_user_id' => $payer->getKey()])->save();

    $note = creditNoteDocNote($order);
    (new GenerateCreditNoteDocument($note->id, $order->brand_id))
        ->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    $url = URL::temporarySignedRoute(
        'commerce.my.credit-note.document',
        now()->addMinutes(30),
        ['creditNote' => $note->refresh()->getKey()],
        absolute: false,
    );

    $this->actingAs($stranger)->get($url)->assertNotFound();
});

it('403s an unsigned request for a credit note document', function (): void {
    $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    $payer = User::factory()->create();
    $order = creditNoteDocOrder();
    $order->forceFill(['payer_user_id' => $payer->getKey()])->save();

    $note = creditNoteDocNote($order);
    (new GenerateCreditNoteDocument($note->id, $order->brand_id))
        ->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    $this->actingAs($payer)
        ->get('/my/credit-notes/'.$note->refresh()->getKey().'/document')
        ->assertForbidden();
});

/**
 * An operator admin, optionally holding `ViewInvoices` — the capability
 * `Admin\CreditNoteDocumentController` reads through `CreditNotesQuery`, the
 * same one invoice PDFs use. `$host` must be unique per call:
 * `operators.admin_host` is unique (.ai/rules/tests.md).
 */
function creditNoteDocOperatorAdmin(string $host, bool $withViewInvoices = true): User
{
    // The brand the test made already belongs to an operator (BrandFactory): the
    // console admin must be that operator's, or the brand is a stranger's and
    // the download answers 404 (ADR-0015 brand isolation).
    $operator = Operator::query()->first() ?? Operator::factory()->create();
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    $permissions = ['platform.access-admin'];

    if ($withViewInvoices) {
        $permissions[] = Permission::ViewInvoices->value;
    }

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => $withViewInvoices ? 'Operator Admin' : 'Operator Without Invoices',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return $admin;
}

it('lets an operator with ViewInvoices download the sealed credit note document', function (): void {
    $brand = $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    $note = creditNoteDocNote(creditNoteDocOrder());
    (new GenerateCreditNoteDocument($note->id, $brand->id))
        ->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    $admin = creditNoteDocOperatorAdmin('admin.credit-note-docs-ok.test');

    $this->actingAs($admin)
        ->get('http://admin.credit-note-docs-ok.test/admin/credit-notes/'.$note->refresh()->getKey().'/document')
        ->assertOk()
        ->assertHeader('content-disposition', 'attachment; filename='.$note->credit_note_number.'.pdf');
});

it('403s an operator without ViewInvoices on the admin credit note document route', function (): void {
    $brand = $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    $note = creditNoteDocNote(creditNoteDocOrder());
    (new GenerateCreditNoteDocument($note->id, $brand->id))
        ->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    $admin = creditNoteDocOperatorAdmin('admin.credit-note-docs-forbidden.test', withViewInvoices: false);

    $this->actingAs($admin)
        ->get('http://admin.credit-note-docs-forbidden.test/admin/credit-notes/'.$note->refresh()->getKey().'/document')
        ->assertForbidden();
});

it('404s the admin credit note document route when nothing has been generated yet', function (): void {
    $this->withBrand();

    // A bare factory row, deliberately not routed through IssueCreditNote:
    // that would dispatch GenerateCreditNoteDocument, which — synchronous
    // under RefreshDatabase — would seal a document and defeat the point
    // of this test. billing_party/seller are NOT NULL columns
    // (.ai/rules/tests.md-adjacent: CreditNoteFactory defaults both to
    // null), so an Invoice supplies real snapshots for them.
    $invoice = Invoice::factory()->create();
    $note = CreditNote::factory()->create([
        'order_id' => $invoice->order_id,
        'billing_party' => $invoice->billing_party,
        'seller' => $invoice->seller,
    ]);
    $admin = creditNoteDocOperatorAdmin('admin.credit-note-docs-missing.test');

    $this->actingAs($admin)
        ->get('http://admin.credit-note-docs-missing.test/admin/credit-notes/'.$note->getKey().'/document')
        ->assertNotFound();
});

it('states the line\'s own VAT rate on a partial credit note (#7)', function (): void {
    // Before D-REG-15 `IssueCreditNote` copied the invoice's net and tax and
    // overrode only the gross, so a partial note printed the *whole*
    // invoice's amounts beside a smaller total and the derived rate was a
    // number nobody had charged.
    $brand = $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    $order = creditNoteDocOrder();
    creditNoteDocInvoice($order);

    // One unit of a 100.00 net line at 19%.
    $note = app(IssueCreditNote::class)->handle(
        order: $order,
        reasonCode: IssueCreditNote::REASON_REFUND,
        totalGross: '59.50',
        totalNet: '50.00',
        totalTax: '9.50',
        reductionKey: (string) Str::ulid(),
    );

    expect(bcadd((string) $note->total_net, (string) $note->total_tax, 2))
        ->toBe((string) $note->total_gross);

    (new GenerateCreditNoteDocument($note->id, $brand->id))
        ->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    $bytes = Storage::disk('invoices')->get($note->refresh()->document_path);
    $reader = ZugferdDocumentPdfReader::readAndGuessFromContent($bytes);

    $reader->firstDocumentTax();
    $reader->getDocumentTax($categoryCode, $typeCode, $basisAmount, $calculatedAmount, $rateApplicablePercent, $exemptionReason, $exemptionReasonCode, $lineTotalBasisAmount, $allowanceChargeBasisAmount, $taxPointDate, $dueDateTypeCode);

    expect($rateApplicablePercent)->toEqualWithDelta(19.0, 0.001)
        ->and($basisAmount)->toEqualWithDelta(50.0, 0.001)
        ->and($calculatedAmount)->toEqualWithDelta(9.5, 0.001);

    $reader->getDocumentSummation($grandTotal, $duePayable, $lineTotal, $charge, $allowance, $taxBasis, $tax, $rounding, $totalPrepaid);

    expect($grandTotal)->toEqualWithDelta(59.5, 0.001)
        ->and($taxBasis)->toEqualWithDelta(50.0, 0.001)
        ->and($tax)->toEqualWithDelta(9.5, 0.001);
});

/**
 * #7 / D-0.8.2-1: the document half of the mixed-rate case.
 *
 * Two lines, 19% and 7%. The invoice's own allocation blends to 15.00%,
 * and while a credit note carried totals alone that blend is what the
 * Factur-X document stated for *any* partial one — a `BG-23` group at a
 * rate nobody charged. Now the document carries one position per credited
 * line and one tax group per rate.
 */
function creditNoteDocMixedRateOrder(): array
{
    $order = Order::factory()->paid()->create([
        'total_net' => '300.00',
        'total_tax' => '45.00',
        'total_gross' => '345.00',
    ]);

    $standard = OrderLine::factory()->forOrder($order)->create([
        'position' => 1,
        'label' => 'Konferenzticket',
        'quantity' => 2,
        'unit_amount_net' => '100.00',
        'tax_class' => TaxClass::Standard,
        'tax_rate' => '19.00',
        'line_net' => '200.00',
        'line_tax' => '38.00',
        'line_gross' => '238.00',
    ]);

    $reduced = OrderLine::factory()->forOrder($order)->create([
        'position' => 2,
        'label' => 'Tagungsband',
        'quantity' => 1,
        'unit_amount_net' => '100.00',
        'tax_class' => TaxClass::Reduced,
        'tax_rate' => '7.00',
        'line_net' => '100.00',
        'line_tax' => '7.00',
        'line_gross' => '107.00',
    ]);

    creditNoteDocInvoice($order);

    return [$order, $standard, $reduced];
}

it('states one tax group per rate on a partial credit note of a mixed-rate invoice (#7)', function (): void {
    $brand = $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    [$order, $standard, $reduced] = creditNoteDocMixedRateOrder();

    // One unit of each line: 100.00 at 19% and 100.00 at 7%.
    $note = app(IssueCreditNote::class)->handle(
        order: $order,
        reasonCode: IssueCreditNote::REASON_REFUND,
        lines: [
            new CreditNoteLineSelectionData($standard->getKey(), 1),
            new CreditNoteLineSelectionData($reduced->getKey(), 1),
        ],
    );

    (new GenerateCreditNoteDocument($note->id, $brand->id))
        ->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    $bytes = Storage::disk('invoices')->get($note->refresh()->document_path);
    $reader = ZugferdDocumentPdfReader::readAndGuessFromContent($bytes);

    $groups = [];
    $reader->firstDocumentTax();

    do {
        $reader->getDocumentTax($categoryCode, $typeCode, $basisAmount, $calculatedAmount, $rate, $exemptionReason, $exemptionReasonCode, $lineTotalBasisAmount, $allowanceChargeBasisAmount, $taxPointDate, $dueDateTypeCode);

        $groups[number_format($rate, 2, '.', '')] = [
            'basis' => round($basisAmount, 2),
            'tax' => round($calculatedAmount, 2),
        ];
    } while ($reader->nextDocumentTax());

    // The whole point of the issue: two groups, each at the rate that was
    // charged. One blended group at 15.00% is what this used to be.
    expect($groups)->toBe([
        '19.00' => ['basis' => 100.0, 'tax' => 19.0],
        '7.00' => ['basis' => 100.0, 'tax' => 7.0],
    ]);

    $positions = 0;
    $reader->firstDocumentPosition();

    do {
        $positions++;
    } while ($reader->nextDocumentPosition());

    expect($positions)->toBe(2);

    $reader->getDocumentSummation($grandTotal, $duePayable, $lineTotal, $charge, $allowance, $taxBasis, $tax, $rounding, $totalPrepaid);

    expect($grandTotal)->toEqualWithDelta(226.0, 0.001)
        ->and($taxBasis)->toEqualWithDelta(200.0, 0.001)
        // 19.00 + 7.00, summed from the printed lines — not 15% of 200.00,
        // which would have been 30.00.
        ->and($tax)->toEqualWithDelta(26.0, 0.001);
});

it('keeps BR-CO-16 on the document: TotalPrepaidAmount and DuePayableAmount = GrandTotal - TotalPrepaid, whole or partial (#445)', function (): void {
    $brand = $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    [$order] = creditNoteDocMixedRateOrder();

    $whole = app(IssueCreditNote::class)->handle($order, IssueCreditNote::REASON_REFUND);
    $partialOrder = creditNoteDocMixedRateOrder();
    $partial = app(IssueCreditNote::class)->handle(
        order: $partialOrder[0],
        reasonCode: IssueCreditNote::REASON_REFUND,
        lines: [new CreditNoteLineSelectionData($partialOrder[1]->getKey(), 1)],
    );

    foreach ([$whole, $partial] as $note) {
        (new GenerateCreditNoteDocument($note->id, $brand->id))
            ->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

        $bytes = Storage::disk('invoices')->get($note->refresh()->document_path);

        // The CII XML as the validator sees it, not through the reader.
        $xml = ZugferdDocumentPdfReader::getXmlFromContent($bytes);
        $grand = (float) $note->total_gross;

        preg_match('~<ram:TotalPrepaidAmount>([0-9.]+)</ram:TotalPrepaidAmount>~', $xml, $prepaid);
        preg_match('~<ram:DuePayableAmount>([0-9.]+)</ram:DuePayableAmount>~', $xml, $due);
        preg_match('~<ram:GrandTotalAmount>([0-9.]+)</ram:GrandTotalAmount>~', $xml, $grandXml);

        expect($prepaid)->not->toBeEmpty()
            ->and((float) $grandXml[1])->toEqualWithDelta($grand, 0.001)
            ->and((float) $due[1])->toEqualWithDelta((float) $grandXml[1] - (float) $prepaid[1], 0.001);
    }
});

it('prints the credited subset line by line with a per-rate breakdown (#7)', function (): void {
    $brand = $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    [$order, $standard, $reduced] = creditNoteDocMixedRateOrder();

    $note = app(IssueCreditNote::class)->handle(
        order: $order,
        reasonCode: IssueCreditNote::REASON_REFUND,
        lines: [
            new CreditNoteLineSelectionData($standard->getKey(), 1),
            new CreditNoteLineSelectionData($reduced->getKey(), 1),
        ],
    );

    // The visual half, asserted on the Blade output rather than the PDF
    // bytes — a rendered PDF is asserted on its magic bytes and never
    // string-matched (`.ai/rules/tickets.md`), so the readable half of this
    // document is checked where it is still text.
    $html = view('commerce::credit-notes.document', [
        'creditNote' => $note->refresh(),
        'invoice' => Invoice::withoutBrandScope()->whereKey($note->invoice_id)->first(),
        'lines' => CreditNoteLine::withoutBrandScope()
            ->where('credit_note_id', $note->getKey())
            ->orderBy('position')
            ->get()
            ->all(),
        'taxGroups' => [
            ['rate' => '19.00', 'net' => '100.00', 'tax' => '19.00', 'gross' => '119.00'],
            ['rate' => '7.00', 'net' => '100.00', 'tax' => '7.00', 'gross' => '107.00'],
        ],
        'dates' => app(OperatorDateTimeFormat::class),
    ])->render();

    expect($html)->toContain('Konferenzticket')
        ->toContain('Tagungsband')
        // Each line's own rate, in the same column the invoice prints it in
        // — written the way the rendering locale (here English) writes it.
        ->toContain('19.00%')
        ->toContain('7.00%')
        // The per-rate breakdown a mixed-rate subset needs: one sum cannot
        // be checked against two bases.
        ->toContain('VAT 19.00% on €100.00')
        ->toContain('VAT 7.00% on €100.00')
        ->toContain('€226.00');
});

it('keeps the summary position for a credit note that names no lines (#7)', function (): void {
    // A whole-invoice credit note has nothing to allocate, so it keeps the
    // shape it always had — one position, one group, the rate derived from
    // its two totals. Every note issued before `credit_note_lines` existed
    // renders this way too, which is a state and not a gap.
    $brand = $this->withBrand();
    Storage::fake('invoices');
    Mail::fake();

    $note = creditNoteDocNote(creditNoteDocOrder());

    (new GenerateCreditNoteDocument($note->id, $brand->id))
        ->handle(app(CreditNoteDocumentRenderer::class), app(ActionDispatcher::class));

    $bytes = Storage::disk('invoices')->get($note->refresh()->document_path);
    $reader = ZugferdDocumentPdfReader::readAndGuessFromContent($bytes);

    $positions = 0;
    $reader->firstDocumentPosition();

    do {
        $positions++;
    } while ($reader->nextDocumentPosition());

    $reader->firstDocumentTax();
    $reader->getDocumentTax($categoryCode, $typeCode, $basisAmount, $calculatedAmount, $rate, $exemptionReason, $exemptionReasonCode, $lineTotalBasisAmount, $allowanceChargeBasisAmount, $taxPointDate, $dueDateTypeCode);

    expect($positions)->toBe(1)
        ->and($rate)->toEqualWithDelta(19.0, 0.001)
        ->and($reader->nextDocumentTax())->toBeFalse();
});
