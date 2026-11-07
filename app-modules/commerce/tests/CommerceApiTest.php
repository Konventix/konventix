<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\BookkeepingSettings;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * #744: the shop (products, categories, coupons), the order reads, the
 * documents, the settings reads and the event figures through the token API,
 * over the console's own Queries and Actions. Helper names prefixed `comApi`
 * (Pest helpers are process-global, .ai/rules/tests.md).
 */
const COM_API_READ = ['commerce.view-products', 'commerce.view-orders', 'commerce.view-invoices'];
const COM_API_ALL = [
    'commerce.view-products', 'commerce.manage-products', 'commerce.manage-coupons', 'commerce.view-orders', 'commerce.view-invoices',
    'commerce.manage-settlement-account', 'commerce.manage-brand-settings', 'commerce.manage-waiting-room', 'commerce.export-bookkeeping',
    'commerce.book-manual-payment',
];

/**
 * @param  list<string>  $permissions
 * @return array{secret: string, brand: Brand, other: Brand, token: ApiToken, operator: Operator}
 */
function comApiWorld(array $permissions = COM_API_ALL): array
{
    [$operator, $token, $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other']);
    app(BrandContext::class)->set($brand);

    return ['secret' => $secret, 'brand' => $brand, 'other' => $other, 'token' => $token, 'operator' => $operator];
}

/** Runs the callback with another brand in context, then restores the first. */
function comApiAs(Brand $inner, Brand $outer, Closure $callback): mixed
{
    app(BrandContext::class)->set($inner);
    $result = $callback();
    app(BrandContext::class)->set($outer);

    return $result;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function comApiProductBody(array $overrides = []): array
{
    return [
        'name' => 'Hoodie', 'slug' => 'hoodie', 'description' => null, 'eventId' => null, 'imageMediaId' => null,
        'taxClass' => 'standard', 'unitAmountNet' => '25.00', 'priceDisplay' => 'gross', 'published' => true,
        'stockCapacity' => 10, 'variants' => [], ...$overrides,
    ];
}

function comApiAudit(string $action): object
{
    return DB::table('audit_log_entries')->where('action', $action)->sole();
}

it('creates, shows, lists, replaces and deletes a product, audited with the token', function (): void {
    ['secret' => $secret, 'token' => $token, 'brand' => $brand] = comApiWorld();

    $id = $this->postJson(apiUrl('brands/sxlan/products'), comApiProductBody(), apiHeaders($secret))
        ->assertStatus(201)
        ->assertJsonPath('data.slug', 'hoodie')
        ->assertJsonPath('data.brandId', $brand->id)
        ->assertJsonPath('data.variants.0.stockCapacity', 10)
        ->assertJsonPath('data.variants.0.remaining', 10)
        ->json('data.id');
    $entry = comApiAudit('commerce.product.saved');
    expect($entry->actor_type)->toBe('api_token')->and($entry->actor_id)->toBe((string) $token->getKey())->and($entry->subject_id)->toBe($id);

    $this->getJson(apiUrl("brands/sxlan/products/{$id}"), apiHeaders($secret))->assertOk()->assertJsonPath('data.name', 'Hoodie');
    $this->getJson(apiUrl("brands/sxlan/products/{$id}/variants"), apiHeaders($secret))->assertOk()->assertJsonPath('meta.count', 1);
    $this->getJson(apiUrl('brands/sxlan/products?published=1&search=hood'), apiHeaders($secret))
        ->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.published', true);
    $this->getJson(apiUrl('brands/sxlan/products?published=0'), apiHeaders($secret))->assertOk()->assertJsonPath('meta.count', 0);

    $this->putJson(apiUrl("brands/sxlan/products/{$id}"), comApiProductBody(['name' => 'Zip hoodie', 'published' => false]), apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.name', 'Zip hoodie')->assertJsonPath('data.published', false);
    // A slug a second product of the brand has is the Action's 422.
    $this->postJson(apiUrl('brands/sxlan/products'), comApiProductBody(['slug' => 'second']), apiHeaders($secret))->assertStatus(201);
    $this->postJson(apiUrl('brands/sxlan/products'), comApiProductBody(['slug' => 'second']), apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['slug']);

    $this->deleteJson(apiUrl("brands/sxlan/products/{$id}"), [], apiHeaders($secret))->assertNoContent();
    expect(Product::withoutBrandScope()->whereKey($id)->exists())->toBeFalse()
        ->and(comApiAudit('commerce.product.deleted')->subject_id)->toBe($id);
});

it('refuses a product write without the capability, and finds no product of another brand', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = comApiWorld();
    $foreign = comApiAs($other, $brand, fn () => productOf($other));
    $mine = productOf($brand);

    [, , $viewOnly] = apiTokenFor(['commerce.view-products']);
    $this->getJson(apiUrl("brands/sxlan/products/{$mine->id}"), apiHeaders($viewOnly))->assertOk();
    $this->postJson(apiUrl('brands/sxlan/products'), comApiProductBody(), apiHeaders($viewOnly))->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/products/{$mine->id}"), comApiProductBody(), apiHeaders($viewOnly))->assertForbidden();
    $this->deleteJson(apiUrl("brands/sxlan/products/{$mine->id}"), [], apiHeaders($viewOnly))->assertForbidden();
    [, , $none] = apiTokenFor(['commerce.view-orders']);
    $this->getJson(apiUrl('brands/sxlan/products'), apiHeaders($none))->assertForbidden();

    $this->getJson(apiUrl("brands/sxlan/products/{$foreign->id}"), apiHeaders($secret))->assertNotFound();
    $this->putJson(apiUrl("brands/sxlan/products/{$foreign->id}"), comApiProductBody(), apiHeaders($secret))->assertNotFound();
    $this->deleteJson(apiUrl("brands/sxlan/products/{$foreign->id}"), [], apiHeaders($secret))->assertNotFound();
    $this->getJson(apiUrl('brands/sxlan/products/not-an-id'), apiHeaders($secret))->assertNotFound();
    expect(Product::withoutBrandScope()->whereKey($foreign->id)->exists())->toBeTrue();
});

it('keeps nothing of a product dry run, and audits nothing', function (): void {
    ['secret' => $secret] = comApiWorld();

    $this->postJson(apiUrl('brands/sxlan/products?dryRun=true'), comApiProductBody(), apiHeaders($secret))->assertStatus(201);

    expect(Product::withoutBrandScope()->count())->toBe(0)
        ->and(ProductVariant::withoutBrandScope()->count())->toBe(0)
        ->and(DB::table('audit_log_entries')->where('action', 'commerce.product.saved')->count())->toBe(0);
});

it('refuses to delete a product an order refers to', function (): void {
    ['secret' => $secret, 'brand' => $brand] = comApiWorld();
    $product = productOf($brand);
    $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'brand_id' => $brand->id]);
    $order = deferredCartOrder(['product']);
    $order->lines()->update(['settles_kind' => 'product', 'settles_ref' => $variant->id]);

    $this->deleteJson(apiUrl("brands/sxlan/products/{$product->id}"), [], apiHeaders($secret))->assertStatus(422);
    expect(Product::withoutBrandScope()->whereKey($product->id)->exists())->toBeTrue();
});

it('creates, lists, replaces and deletes a category, refusing the delete while it holds products', function (): void {
    ['secret' => $secret, 'token' => $token, 'brand' => $brand, 'other' => $other] = comApiWorld();

    $id = $this->postJson(apiUrl('brands/sxlan/product-categories'), ['name' => 'Merch', 'slug' => 'merch', 'position' => 1], apiHeaders($secret))
        ->assertStatus(201)->assertJsonPath('data.productCount', 0)->assertJsonPath('data.brandName', $brand->name)->json('data.id');
    expect(comApiAudit('commerce.product-category.saved')->actor_id)->toBe((string) $token->getKey());
    comApiAs($other, $brand, fn () => ProductCategory::factory()->create(['brand_id' => $other->id]));
    productOf($brand, ['category_id' => $id]);

    $this->getJson(apiUrl('brands/sxlan/product-categories'), apiHeaders($secret))
        ->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.productCount', 1);
    $this->getJson(apiUrl("brands/sxlan/product-categories/{$id}"), apiHeaders($secret))->assertOk()->assertJsonPath('data.slug', 'merch');
    $this->putJson(apiUrl("brands/sxlan/product-categories/{$id}"), ['name' => 'Shirts', 'slug' => 'merch', 'position' => 2], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.name', 'Shirts');
    $this->deleteJson(apiUrl("brands/sxlan/product-categories/{$id}"), [], apiHeaders($secret))->assertStatus(422);

    Product::withoutBrandScope()->where('category_id', $id)->delete();
    $this->deleteJson(apiUrl("brands/sxlan/product-categories/{$id}?dryRun=true"), [], apiHeaders($secret))->assertNoContent();
    expect(ProductCategory::withoutBrandScope()->whereKey($id)->exists())->toBeTrue();
    $this->deleteJson(apiUrl("brands/sxlan/product-categories/{$id}"), [], apiHeaders($secret))->assertNoContent();
    expect(ProductCategory::withoutBrandScope()->whereKey($id)->exists())->toBeFalse();
});

it('refuses a category write without the capability, and finds no category of another brand', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = comApiWorld();
    $foreign = comApiAs($other, $brand, fn () => ProductCategory::factory()->create(['brand_id' => $other->id]));

    [, , $viewOnly] = apiTokenFor(['commerce.view-products']);
    $this->getJson(apiUrl('brands/sxlan/product-categories'), apiHeaders($viewOnly))->assertOk();
    $this->postJson(apiUrl('brands/sxlan/product-categories'), ['name' => 'A', 'slug' => 'a', 'position' => 0], apiHeaders($viewOnly))->assertForbidden();
    $this->putJson(apiUrl("brands/sxlan/product-categories/{$foreign->id}"), ['name' => 'A', 'slug' => 'a', 'position' => 0], apiHeaders($viewOnly))->assertForbidden();

    $this->getJson(apiUrl("brands/sxlan/product-categories/{$foreign->id}"), apiHeaders($secret))->assertNotFound();
    $this->putJson(apiUrl("brands/sxlan/product-categories/{$foreign->id}"), ['name' => 'A', 'slug' => 'a', 'position' => 0], apiHeaders($secret))->assertNotFound();
    $this->deleteJson(apiUrl("brands/sxlan/product-categories/{$foreign->id}"), [], apiHeaders($secret))->assertNotFound();
});

it('shows a coupon, switches it off and on, archives it, with audit, dry run and refusals', function (): void {
    ['secret' => $secret, 'token' => $token, 'brand' => $brand, 'other' => $other] = comApiWorld();
    $coupon = Coupon::factory()->create(['starts_at' => now()->subDay()]);
    $foreign = comApiAs($other, $brand, fn () => Coupon::factory()->create(['starts_at' => now()->subDay()]));
    $base = "brands/sxlan/coupons/{$coupon->id}";

    $this->getJson(apiUrl($base), apiHeaders($secret))->assertOk()->assertJsonPath('data.id', $coupon->id)->assertJsonPath('data.status', 'active');
    $this->postJson(apiUrl("{$base}/disable"), [], apiHeaders($secret))->assertOk()->assertJsonPath('data.status', 'disabled');
    expect(comApiAudit('commerce.coupon.disabled')->actor_id)->toBe((string) $token->getKey());

    $this->postJson(apiUrl("{$base}:enable?dryRun=true"), [], apiHeaders($secret))->assertOk()->assertJsonPath('data.status', 'active');
    expect($coupon->refresh()->disabled_at)->not->toBeNull()
        ->and(DB::table('audit_log_entries')->where('action', 'commerce.coupon.enabled')->count())->toBe(0);
    $this->postJson(apiUrl("{$base}:enable"), [], apiHeaders($secret))->assertOk()->assertJsonPath('data.status', 'active');
    expect(comApiAudit('commerce.coupon.enabled')->subject_id)->toBe($coupon->id);

    $this->postJson(apiUrl("{$base}:archive"), [], apiHeaders($secret))->assertOk()->assertJsonPath('data.status', 'archived');
    expect($coupon->refresh()->archived_at)->not->toBeNull()->and(comApiAudit('commerce.coupon.archived')->subject_id)->toBe($coupon->id);
    // An archived coupon stays archived and off.
    $this->postJson(apiUrl("{$base}:enable"), [], apiHeaders($secret))->assertOk()->assertJsonPath('data.status', 'archived');

    foreach (['', ':enable', ':archive'] as $suffix) {
        $foreignUrl = apiUrl("brands/sxlan/coupons/{$foreign->id}{$suffix}");
        $suffix === '' ? $this->getJson($foreignUrl, apiHeaders($secret))->assertNotFound() : $this->postJson($foreignUrl, [], apiHeaders($secret))->assertNotFound();
    }
    [, , $none] = apiTokenFor(['commerce.view-orders']);
    $this->getJson(apiUrl($base), apiHeaders($none))->assertForbidden();
    $this->postJson(apiUrl("{$base}:archive"), [], apiHeaders($none))->assertForbidden();
});

it('lists the codes of a coupon as a personal-data read and switches one off', function (): void {
    ['secret' => $secret, 'token' => $token, 'brand' => $brand, 'other' => $other] = comApiWorld();
    $coupon = Coupon::factory()->create(['starts_at' => now()->subDay()]);
    $code = CouponCode::factory()->create(['coupon_id' => $coupon->id, 'owner_user_id' => (string) Str::ulid()]);
    $foreignCoupon = comApiAs($other, $brand, fn () => Coupon::factory()->create(['starts_at' => now()->subDay()]));
    $foreignCode = comApiAs($other, $brand, fn () => CouponCode::factory()->create(['coupon_id' => $foreignCoupon->id]));

    $this->getJson(apiUrl("brands/sxlan/coupons/{$coupon->id}/codes"), apiHeaders($secret))
        ->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.code', $code->code)->assertJsonPath('data.0.ownerUserId', $code->owner_user_id)->assertJsonPath('data.0.disabled', false);
    expect(DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->count())->toBe(1);

    $url = "brands/sxlan/coupons/{$coupon->id}/codes/{$code->id}:disable";
    $this->postJson(apiUrl("{$url}?dryRun=true"), [], apiHeaders($secret))->assertOk()->assertJsonPath('data.disabled', true);
    expect($code->refresh()->disabled_at)->toBeNull();
    $this->postJson(apiUrl($url), [], apiHeaders($secret))->assertOk()->assertJsonPath('data.disabled', true);
    expect($code->refresh()->disabled_at)->not->toBeNull()->and(comApiAudit('commerce.coupon-code.disabled')->actor_id)->toBe((string) $token->getKey());

    $this->postJson(apiUrl("brands/sxlan/coupons/{$coupon->id}/codes/{$foreignCode->id}:disable"), [], apiHeaders($secret))->assertNotFound();
    $this->getJson(apiUrl("brands/sxlan/coupons/{$foreignCoupon->id}/codes"), apiHeaders($secret))->assertNotFound();
    [, , $none] = apiTokenFor(['commerce.view-orders']);
    $this->getJson(apiUrl("brands/sxlan/coupons/{$coupon->id}/codes"), apiHeaders($none))->assertForbidden();
    $this->postJson(apiUrl($url), [], apiHeaders($none))->assertForbidden();
});

it('gives a spent coupon use back with a reason, audited, and refuses the rest', function (): void {
    ['secret' => $secret, 'token' => $token, 'brand' => $brand, 'other' => $other] = comApiWorld();
    $coupon = Coupon::factory()->create(['starts_at' => now()->subDay()]);
    $code = CouponCode::factory()->create(['coupon_id' => $coupon->id]);
    $spent = CouponRedemption::factory()->create(['coupon_code_id' => $code->id, 'coupon_id' => $coupon->id, 'state' => CouponRedemptionState::Spent, 'spent_at' => now()]);
    $held = CouponRedemption::factory()->create(['coupon_code_id' => $code->id, 'coupon_id' => $coupon->id, 'state' => CouponRedemptionState::Reserved, 'order_id' => deferredInvoiceOrder('20.00')->id]);
    $foreignCoupon = comApiAs($other, $brand, fn () => Coupon::factory()->create(['starts_at' => now()->subDay()]));
    $foreignRedemption = comApiAs($other, $brand, fn () => CouponRedemption::factory()->create(['coupon_code_id' => CouponCode::factory()->create(['coupon_id' => $foreignCoupon->id])->id, 'coupon_id' => $foreignCoupon->id, 'state' => CouponRedemptionState::Spent]));
    $path = fn (CouponRedemption $row, Coupon $of): string => apiUrl("brands/sxlan/coupons/{$of->id}/redemptions/{$row->id}:give-back");
    $this->postJson($path($spent, $coupon), [], apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['reason']);
    // A dry run is refused: giving a use back is not declared dryRunSafe.
    $this->postJson($path($spent, $coupon).'?dryRun=true', ['reason' => 'x'], apiHeaders($secret))->assertStatus(400)->assertJsonPath('code', 'dry_run_unsupported');
    expect($spent->refresh()->state)->toBe(CouponRedemptionState::Spent);

    $this->postJson($path($spent, $coupon), ['reason' => 'Paid twice by mistake'], apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.state', 'released')->assertJsonPath('data.releasedReason', 'Paid twice by mistake');
    $entry = comApiAudit('commerce.coupon.use-given-back');
    expect($entry->subject_id)->toBe($spent->id)->and($entry->actor_type)->toBe('api_token')->and($entry->actor_id)->toBe((string) $token->getKey());

    // A reserved use an order holds comes back with its order; another brand's row does not exist.
    $this->postJson($path($held, $coupon), ['reason' => 'x'], apiHeaders($secret))->assertStatus(422);
    $this->postJson($path($foreignRedemption, $foreignCoupon), ['reason' => 'x'], apiHeaders($secret))->assertNotFound();
    [, , $none] = apiTokenFor(['commerce.view-orders']);
    $this->postJson($path($held, $coupon), ['reason' => 'x'], apiHeaders($none))->assertForbidden();
});

it('lists orders with filters, shows one end to end and audits both as personal data reads', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = comApiWorld();
    $paid = deferredInvoiceOrder('119.00');
    $paid->forceFill(['status' => OrderStatus::Paid, 'paid_at' => now(), 'event_id' => '01J00000000000000000000011'])->save();
    $pending = deferredInvoiceOrder('50.00');
    deferredPendingPayment($pending);
    deferredInvoiceOrder('10.00')->forceFill(['status' => OrderStatus::Abandoned])->save();
    $foreign = comApiAs($other, $brand, fn () => deferredInvoiceOrder('5.00'));

    $this->getJson(apiUrl('brands/sxlan/orders'), apiHeaders($secret))->assertOk()->assertJsonPath('meta.count', 2)->assertJsonMissingPath('data.0.lines');
    $this->getJson(apiUrl('brands/sxlan/orders?status=paid'), apiHeaders($secret))->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $paid->id)->assertJsonPath('data.0.billingName', 'Erika Musterfrau');
    $this->getJson(apiUrl('brands/sxlan/orders?view=awaiting-settlement'), apiHeaders($secret))->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $pending->id)->assertJsonPath('data.0.provider', null);
    $this->getJson(apiUrl('brands/sxlan/orders?view=abandoned'), apiHeaders($secret))->assertJsonPath('meta.count', 1);
    $this->getJson(apiUrl('brands/sxlan/orders?event=01J00000000000000000000011'), apiHeaders($secret))->assertJsonPath('meta.count', 1);
    $this->getJson(apiUrl('brands/sxlan/orders?status=nonsense'), apiHeaders($secret))->assertStatus(422);

    $this->getJson(apiUrl("brands/sxlan/orders/{$paid->id}"), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.order.id', $paid->id)
        ->assertJsonPath('data.order.brandId', $brand->id)
        ->assertJsonPath('data.order.totalGross', '119.00')
        ->assertJsonPath('data.order.billingParty.recipientName', 'Erika Musterfrau')
        ->assertJsonPath('data.lines.0.label', 'Wochenendticket')
        ->assertJsonPath('data.lines.0.remainingQuantity', 1)
        ->assertJsonPath('data.invoice', null)
        ->assertJsonPath('data.payments', [])
        ->assertJsonPath('data.creditNotes', []);
    $this->getJson(apiUrl("brands/sxlan/orders/{$foreign->id}"), apiHeaders($secret))->assertNotFound();
    $this->getJson(apiUrl('brands/sxlan/orders/not-an-id'), apiHeaders($secret))->assertNotFound();

    expect(DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->count())->toBe(6);
    [, , $none] = apiTokenFor(['commerce.view-products']);
    $this->getJson(apiUrl('brands/sxlan/orders'), apiHeaders($none))->assertForbidden();
    $this->getJson(apiUrl("brands/sxlan/orders/{$paid->id}"), apiHeaders($none))->assertForbidden();
});

it('lists the bank-transfer orders past their due day', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = comApiWorld();
    $late = commerceAwaitingBankTransferOrder($brand, now()->subDays(3)->toDateString());
    commerceAwaitingBankTransferOrder($brand, now()->addDays(3)->toDateString());
    comApiAs($other, $brand, fn () => commerceAwaitingBankTransferOrder($other, now()->subDays(3)->toDateString()));

    $this->getJson(apiUrl('brands/sxlan/orders/overdue-bank-transfers'), apiHeaders($secret))
        ->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $late->id)->assertJsonPath('data.0.daysOverdue', 3);
    [, , $none] = apiTokenFor(['commerce.view-products']);
    $this->getJson(apiUrl('brands/sxlan/orders/overdue-bank-transfers'), apiHeaders($none))->assertForbidden();
});

it('streams the archived invoice and credit-note PDFs, and finds none of another brand', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = comApiWorld();
    Storage::fake('local');
    $order = deferredInvoiceOrder('119.00');
    Storage::disk('local')->put('invoices/a.pdf', '%PDF-invoice');
    Storage::disk('local')->put('invoices/c.pdf', '%PDF-credit');
    $invoice = Invoice::factory()->create(['order_id' => $order->id, 'document_disk' => 'local', 'document_path' => 'invoices/a.pdf']);
    $note = CreditNote::factory()->create(['order_id' => $order->id, 'document_disk' => 'local', 'document_path' => 'invoices/c.pdf']);
    $bare = Invoice::factory()->create(['order_id' => $order->id, 'document_path' => null]);
    $foreign = comApiAs($other, $brand, fn () => Invoice::factory()->create(['order_id' => deferredInvoiceOrder('5.00')->id, 'document_disk' => 'local', 'document_path' => 'invoices/a.pdf']));

    $this->get(apiUrl("brands/sxlan/invoices/{$invoice->id}/document"), apiHeaders($secret))->assertOk()->assertDownload($invoice->invoice_number.'.pdf');
    $this->get(apiUrl("brands/sxlan/credit-notes/{$note->id}/document"), apiHeaders($secret))->assertOk()->assertDownload($note->credit_note_number.'.pdf');
    $this->get(apiUrl("brands/sxlan/invoices/{$bare->id}/document"), apiHeaders($secret))->assertNotFound();
    $this->get(apiUrl("brands/sxlan/invoices/{$foreign->id}/document"), apiHeaders($secret))->assertNotFound();
    expect(DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->count())->toBe(2);

    [, , $none] = apiTokenFor(['commerce.view-orders']);
    $this->get(apiUrl("brands/sxlan/invoices/{$invoice->id}/document"), apiHeaders($none))->assertForbidden();
});

it('reads the settlement accounts without a bank detail, and the settings of the brand', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = comApiWorld();
    $transfer = SettlementAccount::factory()->create(['provider' => SettlementAccount::PROVIDER_BANK_TRANSFER, 'details' => ['iban' => 'DE02120300000000202051', 'holder' => 'SXLAN e.V.'], 'label' => 'Bank']);
    comApiAs($other, $brand, fn () => SettlementAccount::factory()->create(['provider' => SettlementAccount::PROVIDER_ON_SITE]));

    $answer = $this->getJson(apiUrl('brands/sxlan/settlement-accounts'), apiHeaders($secret))->assertOk()->assertJsonPath('meta.count', 1)->assertJsonPath('data.0.id', $transfer->id)->assertJsonPath('data.0.provider', 'bank_transfer');
    expect($answer->getContent())->not->toContain('DE02120300000000202051')->not->toContain('SXLAN e.V.');

    $this->getJson(apiUrl('brands/sxlan/commerce-settings'), apiHeaders($secret))->assertOk()->assertJsonPath('data.reversalRepaymentDays', 7)->assertJsonPath('data.defaultPaymentMethod', null);
    $this->getJson(apiUrl('brands/sxlan/waiting-room-settings'), apiHeaders($secret))->assertOk()->assertJsonPath('data.admitPerInterval', 50)->assertJsonPath('data.admissionTtlMinutes', 30);

    [, , $none] = apiTokenFor(['commerce.view-orders']);
    foreach (['settlement-accounts', 'commerce-settings', 'waiting-room-settings'] as $path) {
        $this->getJson(apiUrl("brands/sxlan/{$path}"), apiHeaders($none))->assertForbidden();
    }
});

it('answers the money numbers of an event from the shared figures, and none of another brand', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other] = comApiWorld();
    $event = '01J00000000000000000000011';
    $order = deferredInvoiceOrder('100.00');
    $order->forceFill(['event_id' => $event, 'status' => OrderStatus::Paid])->save();
    $open = deferredInvoiceOrder('30.00');
    $open->forceFill(['event_id' => $event])->save();
    deferredPendingPayment($open);
    comApiAs($other, $brand, function () use ($event): void {
        deferredInvoiceOrder('900.00')->forceFill(['event_id' => $event, 'status' => OrderStatus::Paid])->save();
    });

    $this->getJson(apiUrl("brands/sxlan/events/{$event}/commerce-stats"), apiHeaders($secret))
        ->assertOk()
        ->assertJsonPath('data.paid.0.gross', '100.00')
        ->assertJsonPath('data.paid.0.count', 1)
        ->assertJsonPath('data.open.0.provider', 'bank_transfer')
        ->assertJsonPath('data.open.0.gross', '30.00')
        ->assertJsonPath('data.reversed', []);
    [, , $none] = apiTokenFor(['commerce.view-products']);
    $this->getJson(apiUrl("brands/sxlan/events/{$event}/commerce-stats"), apiHeaders($none))->assertForbidden();
});

it('reads the bookkeeping settings and downloads the DATEV and journal files, operator level', function (): void {
    ['secret' => $secret, 'operator' => $operator] = comApiWorld();
    BookkeepingSettings::factory()->create(['operator_id' => $operator->getKey(), 'consultant_number' => 4711]);

    $this->getJson(apiUrl('bookkeeping/settings'), apiHeaders($secret))->assertOk()->assertJsonPath('data.consultantNumber', 4711)->assertJsonPath('data.glAccountLength', 4);
    $this->get(apiUrl('bookkeeping/journal?year=2026&month=11'), apiHeaders($secret))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=utf-8');
    $this->get(apiUrl('bookkeeping/datev?year=2026&month=11'), apiHeaders($secret))->assertOk();
    $this->get(apiUrl('bookkeeping/datev?year=1999&month=13'), apiHeaders($secret))->assertStatus(422);
    expect(DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->count())->toBe(2);

    [, , $none] = apiTokenFor(['commerce.view-orders']);
    foreach (['bookkeeping/settings', 'bookkeeping/datev?year=2026&month=11', 'bookkeeping/journal?year=2026&month=11'] as $path) {
        $this->getJson(apiUrl($path), apiHeaders($none))->assertForbidden();
    }
});
