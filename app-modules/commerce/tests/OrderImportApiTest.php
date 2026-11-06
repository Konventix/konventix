<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Konventix\Commerce\Actions\Imports\ImportOrder;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Imports\CommerceImportSummary;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Identity\Actions\Imports\ImportAccount;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Actions\Imports\ImportRegistration;
use Konventix\Registration\Models\Registration;

/**
 * Helper names prefixed `orderImport`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 *
 * @return array{0: Brand, 1: string} brand (sxlan), secret; accounts user:919/user:902 and registrations ticket:503/ticket:504 are recorded
 */
function orderImportFixture(bool $smallBusiness = true): array
{
    [$operator, , $secret] = apiTokenFor(['platform.import-data']);
    $operator->forceFill(['small_business_scheme' => $smallBusiness])->save();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    $refs = app(ExternalReferences::class);

    foreach (['user:919', 'user:902'] as $reference) {
        $refs->record('eventula', 'identity.account', $reference, (string) $brand->getKey(), (string) User::factory()->create()->getKey());
    }
    foreach (['ticket:503', 'ticket:504', 'ticket:505'] as $reference) {
        $refs->record('eventula', 'registration.registration', $reference, (string) $brand->getKey(), (string) Registration::factory()->create()->getKey());
    }

    return [$brand, $secret];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function orderImportItem(array $overrides = []): array
{
    return [
        'reference' => 'purchase:560', 'payer' => 'user:902', 'at' => '2025-10-31T09:12:00Z', 'provider' => 'paypal', 'transactionId' => 'PAYID-1',
        'expectedGross' => '104.00',
        'lines' => [
            ['registration' => 'ticket:503', 'label' => 'Standard + Tasse', 'unitAmountNet' => '52.00', 'taxClass' => 'standard'],
            ['registration' => 'ticket:504', 'label' => 'Standard + Tasse', 'unitAmountNet' => '52.00', 'taxClass' => 'standard'],
        ],
        ...$overrides,
    ];
}

/**
 * @param  list<array<string, mixed>>  $items
 */
function orderImportPost(string $secret, array $items, string $query = ''): TestResponse
{
    return test()->postJson(apiUrl('brands/sxlan/imports/orders?source=eventula'.$query), ['items' => $items], apiHeaders($secret));
}

it('imports a paid order with the Eventula marker, one payment and no invoice', function (): void {
    [, $secret] = orderImportFixture(smallBusiness: true);
    Queue::fake();
    Event::fake([OrderPaid::class]);

    orderImportPost($secret, [orderImportItem()])->assertOk()->assertJsonPath('data.0.status', 'created');

    $order = Order::withoutGlobalScopes()->sole();
    $payment = Payment::withoutGlobalScopes()->where('order_id', $order->id)->sole();

    expect($order->legacy_source)->toBe('eventula')
        ->and($order->legacy_reference)->toBe('purchase:560')
        ->and($order->isLegacy())->toBeTrue()
        ->and($order->status->value)->toBe('paid')
        ->and((string) $order->total_gross)->toBe('104.00')
        ->and((string) $order->total_tax)->toBe('0.00')
        ->and($order->paid_at->toIso8601ZuluString())->toBe('2025-10-31T09:12:00Z')
        ->and($order->created_at->toIso8601ZuluString())->toBe('2025-10-31T09:12:00Z')
        ->and(OrderLine::withoutGlobalScopes()->where('order_id', $order->id)->count())->toBe(2)
        ->and($payment->external_id)->toBeNull()
        ->and($payment->provider)->toBe('paypal')
        ->and($payment->provider_transaction_id)->toBe('PAYID-1')
        ->and((string) $payment->amount)->toBe('104.00')
        ->and($payment->received_at->toIso8601ZuluString())->toBe('2025-10-31T09:12:00Z')
        ->and(Invoice::withoutGlobalScopes()->count())->toBe(0)
        ->and(Carbon::hasTestNow())->toBeFalse();
    Event::assertNotDispatched(OrderPaid::class);
    Queue::assertNotPushed(SendQueuedMessage::class);
    expect(MessageRecord::withoutBrandScope()->where('status_reason', '!=', 'suppressed_import')->count())->toBe(0);
});

it('computes the VAT when the operator is not a small business', function (): void {
    [, $secret] = orderImportFixture(smallBusiness: false);

    orderImportPost($secret, [orderImportItem(['expectedGross' => '123.76'])])->assertJsonPath('data.0.status', 'created');

    $order = Order::withoutGlobalScopes()->sole();
    expect((string) $order->total_gross)->toBe('123.76')->and((string) $order->total_tax)->toBe('19.76');
});

it('refuses a gross that does not match the computed one and writes nothing', function (): void {
    [, $secret] = orderImportFixture(smallBusiness: false);

    orderImportPost($secret, [orderImportItem(['provider' => 'stripe', 'expectedGross' => '104.00'])])
        ->assertOk()->assertJsonPath('data.0.problem.code', 'gross_mismatch')->assertJsonPath('data.0.problem.status', 422);

    expect(Order::withoutGlobalScopes()->count())->toBe(0)->and(Payment::withoutGlobalScopes()->count())->toBe(0);
});

it('refuses a line whose registration is not imported yet', function (): void {
    [, $secret] = orderImportFixture();

    orderImportPost($secret, [orderImportItem(['lines' => [['registration' => 'ticket:999', 'label' => '+1 Tisch', 'unitAmountNet' => '15.00', 'taxClass' => 'standard']], 'expectedGross' => '15.00'])])
        ->assertJsonPath('data.0.problem.code', 'registration_not_imported')->assertJsonPath('data.0.problem.status', 422);

    expect(Order::withoutGlobalScopes()->count())->toBe(0);
});

it('reports an unknown payer as not found', function (): void {
    [, $secret] = orderImportFixture();

    orderImportPost($secret, [orderImportItem(['payer' => 'user:1'])])->assertJsonPath('data.0.problem.code', 'not_found');
});

it('is idempotent on the purchase reference, also inside one batch', function (): void {
    [, $secret] = orderImportFixture();

    orderImportPost($secret, [orderImportItem(), orderImportItem()])
        ->assertJsonPath('data.0.status', 'created')->assertJsonPath('data.1.status', 'existing');
    orderImportPost($secret, [orderImportItem()])->assertJsonPath('data.0.status', 'existing');

    expect(Order::withoutGlobalScopes()->count())->toBe(1)
        ->and(OrderLine::withoutGlobalScopes()->count())->toBe(2)
        ->and(Payment::withoutGlobalScopes()->count())->toBe(1);
});

it('refuses a registration already settled by another imported order with 409', function (): void {
    [, $secret] = orderImportFixture();
    orderImportPost($secret, [orderImportItem()])->assertJsonPath('data.0.status', 'created');

    orderImportPost($secret, [orderImportItem(['reference' => 'purchase:561', 'expectedGross' => '52.00', 'lines' => [
        ['registration' => 'ticket:504', 'label' => 'Standard', 'unitAmountNet' => '52.00', 'taxClass' => 'standard'],
    ]])])->assertJsonPath('data.0.problem.code', 'registration_already_settled')->assertJsonPath('data.0.problem.status', 409);

    expect(Order::withoutGlobalScopes()->count())->toBe(1);
});

it('refuses the same registration twice in one order', function (): void {
    [, $secret] = orderImportFixture();
    $line = ['registration' => 'ticket:503', 'label' => 'Standard', 'unitAmountNet' => '52.00', 'taxClass' => 'standard'];

    orderImportPost($secret, [orderImportItem(['expectedGross' => '104.00', 'lines' => [$line, $line]])])->assertJsonPath('data.0.problem.code', 'validation_failed');

    expect(Order::withoutGlobalScopes()->count())->toBe(0);
});

it('refuses a bad time, provider or amount shape as validation', function (): void {
    [, $secret] = orderImportFixture();

    orderImportPost($secret, [
        orderImportItem(['reference' => 'a', 'at' => '2025-10-31T09:12:00']),
        orderImportItem(['reference' => 'b', 'at' => now()->addDay()->toIso8601ZuluString()]),
        orderImportItem(['reference' => 'c', 'provider' => 'bitcoin']),
        orderImportItem(['reference' => 'd', 'expectedGross' => 'free']),
        orderImportItem(['reference' => 'e', 'lines' => []]),
    ])->assertOk()
        ->assertJsonPath('data.0.problem.code', 'validation_failed')->assertJsonPath('data.1.problem.code', 'validation_failed')
        ->assertJsonPath('data.2.problem.code', 'validation_failed')->assertJsonPath('data.3.problem.code', 'validation_failed')
        ->assertJsonPath('data.4.problem.code', 'validation_failed');

    expect(Order::withoutGlobalScopes()->count())->toBe(0);
});

it('leaves nothing behind on a dry run', function (): void {
    [, $secret] = orderImportFixture();
    Queue::fake();
    Event::fake([OrderPaid::class]);

    orderImportPost($secret, [orderImportItem()], '&dryRun=true')
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.0.status', 'created');

    expect(Order::withoutGlobalScopes()->count())->toBe(0)->and(OrderLine::withoutGlobalScopes()->count())->toBe(0)->and(Payment::withoutGlobalScopes()->count())->toBe(0);
    Queue::assertNothingPushed();
    Event::assertNotDispatched(OrderPaid::class);
    orderImportPost($secret, [orderImportItem()])->assertJsonPath('data.0.status', 'created');
});

it('lists this source\'s imported orders for the brand only', function (): void {
    [$brand, $secret] = orderImportFixture();
    orderImportPost($secret, [orderImportItem()])->assertOk();
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->withBrand($other, function () use ($other): void {
        $stray = Order::factory()->legacy('eventula', 'purchase:1')->create();
        app(ExternalReferences::class)->record('eventula', ImportOrder::ENTITY, 'purchase:1', (string) $other->getKey(), (string) $stray->getKey());
    });
    app(ExternalReferences::class)->record('other-source', ImportOrder::ENTITY, 'purchase:8', (string) $brand->getKey(), (string) Order::withoutGlobalScopes()->first()->getKey());

    $rows = $this->getJson(apiUrl('brands/sxlan/imports/orders?source=eventula'), apiHeaders($secret))->assertOk()->json('data');

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['reference' => 'purchase:560', 'status' => 'paid', 'totalGross' => '104.00', 'provider' => 'paypal'])
        ->and($rows[0]['payments'])->toHaveCount(1)
        ->and($rows[0])->toHaveKeys(['id', 'payerUserId', 'payments']);
});

it('keeps a reference of another brand out of reach', function (): void {
    [$brand, $secret] = orderImportFixture();
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(ExternalReferences::class)->record('eventula', 'registration.registration', 'ticket:700', (string) $other->getKey(), (string) Registration::factory()->create()->getKey());

    orderImportPost($secret, [orderImportItem(['lines' => [['registration' => 'ticket:700', 'label' => 'x', 'unitAmountNet' => '5.00', 'taxClass' => 'standard']], 'expectedGross' => '5.00'])])
        ->assertJsonPath('data.0.problem.code', 'registration_not_imported');
});

it('answers 422 without a source', function (): void {
    [, $secret] = orderImportFixture();

    $this->postJson(apiUrl('brands/sxlan/imports/orders'), ['items' => [orderImportItem()]], apiHeaders($secret))->assertStatus(422);
});

it('needs the import-data permission', function (): void {
    [$operator, , $secret] = apiTokenFor(['commerce.view-orders']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    orderImportPost($secret, [orderImportItem()])->assertOk()->assertJsonPath('data.0.problem.code', 'forbidden');
    expect(Order::withoutGlobalScopes()->count())->toBe(0);
});

it('summarises count, gross, provider split and invoices', function (): void {
    [$brand, $secret] = orderImportFixture();
    orderImportPost($secret, [
        orderImportItem(),
        orderImportItem(['reference' => 'purchase:561', 'provider' => 'cash', 'transactionId' => null, 'expectedGross' => '52.00', 'lines' => [
            ['registration' => 'ticket:505', 'label' => 'Standard', 'unitAmountNet' => '52.00', 'taxClass' => 'standard'],
        ]]),
    ])->assertOk();

    $summary = collect(app()->tagged('konventix.import-summary'))->first(fn ($c) => $c instanceof CommerceImportSummary);

    expect($summary->key())->toBe('orders')
        ->and($summary->summarize((string) $brand->getKey(), now()->subDay()))->toBe([
            'count' => 2, 'gross' => '156.00', 'byProvider' => ['cash' => '52.00', 'paypal' => '104.00'], 'invoices' => 0,
        ]);
});

it('pins the entity strings to the owning modules', function (): void {
    expect(ImportOrder::ACCOUNT_ENTITY)->toBe(ImportAccount::ENTITY)
        ->and(ImportOrder::REGISTRATION_ENTITY)->toBe(ImportRegistration::ENTITY);
});

it('stores an offset time as UTC', function (): void {
    [, $secret] = orderImportFixture();

    orderImportPost($secret, [orderImportItem(['at' => '2025-10-31T10:12:00+01:00'])])->assertJsonPath('data.0.status', 'created');

    $order = Order::withoutGlobalScopes()->sole();
    expect($order->paid_at->toIso8601ZuluString())->toBe('2025-10-31T09:12:00Z')
        ->and(Payment::withoutGlobalScopes()->sole()->received_at->toIso8601ZuluString())->toBe('2025-10-31T09:12:00Z');
});

it('locks the registrations in sorted order before checking them', function (): void {
    [, $secret] = orderImportFixture();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });

    orderImportPost($secret, [orderImportItem()])->assertJsonPath('data.0.status', 'created');

    $lockIds = [];
    $firstCheck = null;
    foreach ($queries as $i => [$sql, $bindings]) {
        if (str_contains($sql, 'pg_advisory_xact_lock') && str_starts_with((string) ($bindings[0] ?? ''), 'order-import-registration|')) {
            $lockIds[] = substr($bindings[0], strlen('order-import-registration|'));
        }
        if ($firstCheck === null && str_contains($sql, 'from "order_lines"') && str_contains($sql, 'settles_ref')) {
            $firstCheck = count($lockIds);
        }
    }
    $sorted = $lockIds;
    sort($sorted);

    expect($lockIds)->toHaveCount(2)->and($lockIds)->toBe($sorted)->and($firstCheck)->toBe(2);
});

it('refuses a registration already on a checkout order line', function (): void {
    [, $secret] = orderImportFixture();
    $order = Order::factory()->create();
    $registrationId = app(ExternalReferences::class)->find('eventula', 'registration.registration', 'ticket:503', (string) Brand::query()->where('slug', 'sxlan')->value('id'));
    OrderLine::factory()->forOrder($order)->create(['settles_kind' => 'registration', 'settles_ref' => $registrationId]);

    orderImportPost($secret, [orderImportItem()])->assertJsonPath('data.0.problem.code', 'registration_already_settled');
});

it('audits a batch once with the counts and the token, and no item data', function (): void {
    [, $secret] = orderImportFixture();
    $token = ApiToken::query()->sole();

    orderImportPost($secret, [
        orderImportItem(),
        orderImportItem(['reference' => 'purchase:561', 'lines' => [['registration' => 'ticket:999', 'label' => 'x', 'unitAmountNet' => '15.00', 'taxClass' => 'standard']], 'expectedGross' => '15.00']),
    ])->assertOk();
    orderImportPost($secret, [orderImportItem()])->assertOk()->assertJsonPath('data.0.status', 'existing');

    $entries = DB::table('audit_log_entries')->where('action', 'platform.import-batch')->orderBy('id')->get();
    expect($entries)->toHaveCount(2)
        ->and($entries[0]->actor_id)->toBe((string) $token->getKey())
        ->and(json_decode($entries[0]->context, true))->toBe(['kind' => 'orders', 'source' => 'eventula', 'created' => 1, 'existing' => 0, 'failed' => 1])
        ->and(json_decode($entries[1]->context, true))->toMatchArray(['kind' => 'orders', 'created' => 0, 'existing' => 1, 'failed' => 0])
        ->and($entries[0]->brand_id)->toBe((string) Brand::query()->where('slug', 'sxlan')->value('id'))
        ->and($entries[0]->context)->not->toContain('purchase:560')->not->toContain('user:902');
});

it('audits nothing for a dry run', function (): void {
    [, $secret] = orderImportFixture();

    orderImportPost($secret, [orderImportItem()], '&dryRun=true')->assertOk();

    expect(DB::table('audit_log_entries')->where('action', 'platform.import-batch')->count())->toBe(0);
});

it('has no MCP tool: money is API only, the listing stays', function (): void {
    $tools = collect(app(McpToolRegistry::class)->all())->keys();

    expect($tools)->not->toContain('import_orders')->and($tools)->toContain('list_imported_orders');
});
