<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Exceptions\ProviderRefusedRefundException;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Settlement\SettlementAdapter;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Extensibility\Models\ApiTokenMoneyMovement;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

/**
 * #744 + #743: the refund through the token API. The limit sits in `RefundOrder`;
 * this proves the endpoint meets it. Helpers prefixed `refApi`.
 */
final class RefApiSpyAdapter implements SettlementAdapter
{
    /** @var list<string> */
    public array $refunds = [];

    public bool $refuse = false;

    /** A failure that leaves open whether the money moved. */
    public bool $unclear = false;

    public function markOrderPaid(string $accountId, Order $order, string $amountPaid, string $currency, string $settlementMethod): Order
    {
        return $order;
    }

    public function refund(string $accountId, Order $order, string $amount, string $currency): ?string
    {
        if ($this->unclear) {
            throw new RuntimeException('connection reset');
        }

        if ($this->refuse) {
            throw ProviderRefusedRefundException::refused('spy', 'no');
        }

        $this->refunds[] = $amount;

        return 're_'.count($this->refunds);
    }
}

/** @return array{secret: string, brand: Brand, other: Brand, token: ApiToken, spy: RefApiSpyAdapter} */
function refApiWorld(int $limit = 0, array $permissions = ['commerce.issue-refunds']): array
{
    [$operator, $token, $secret] = apiTokenFor($permissions, ['money_limit_cents' => $limit]);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other']);
    app(BrandContext::class)->set($brand);
    app(SettlementAdapterRegistry::class)->register('spy', RefApiSpyAdapter::class);
    $spy = app(RefApiSpyAdapter::class);
    app()->instance(RefApiSpyAdapter::class, $spy);

    return ['secret' => $secret, 'brand' => $brand, 'other' => $other, 'token' => $token, 'spy' => $spy];
}

function refApiOrder(string $gross = '119.00'): Order
{
    $order = Order::factory()->paid()->create(['settles_type' => 'registration', 'settles_id' => (string) Str::ulid(), 'total_gross' => $gross]);
    Invoice::factory()->forOrder($order)->create();
    Payment::factory()->succeeded()->create([
        'order_id' => $order->id, 'provider' => 'spy', 'settlement_account_id' => (string) Str::ulid(), 'amount' => $gross, 'currency' => $order->currency,
    ]);

    return $order;
}

const REF_API_BODY = ['reasonCode' => 'customer-request', 'reasonNote' => 'Event cancelled for them'];

it('refuses a refund at limit 0 and over the limit: nothing moves', function (): void {
    ['secret' => $secret, 'spy' => $spy, 'token' => $token] = refApiWorld(0);
    $order = refApiOrder();

    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), REF_API_BODY, apiHeaders($secret))
        ->assertForbidden()->assertJsonPath('code', 'money_limit_exceeded')->assertJsonPath('moneyLimit.requestedCents', 11900);
    $token->forceFill(['money_limit_cents' => 10000])->save();
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), [...REF_API_BODY, 'reasonNote' => 'again'], apiHeaders($secret))
        ->assertForbidden()->assertJsonPath('moneyLimit.remainingCents', 10000);

    expect($spy->refunds)->toBe([])
        ->and($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and(CreditNote::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(0)
        ->and(ApiTokenMoneyMovement::query()->count())->toBe(0);
});

it('refunds within the limit, writes the ledger and audits the token', function (): void {
    ['secret' => $secret, 'spy' => $spy, 'token' => $token] = refApiWorld(11900);
    $order = refApiOrder();

    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), REF_API_BODY, apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.status', 'refunded');

    $row = ApiTokenMoneyMovement::query()->sole();
    expect($spy->refunds)->toBe(['119.00'])
        ->and($row->api_token_id)->toBe($token->id)->and($row->amount_cents)->toBe(11900)->and($row->status)->toBe('confirmed')
        ->and(CreditNote::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(1);
    $audit = DB::table('audit_log_entries')->where('action', 'commerce.order.refunded')->sole();
    expect($audit->actor_type)->toBe('api_token')->and($audit->actor_id)->toBe($token->id)->and($audit->subject_id)->toBe($order->id);
});

it('moves nothing in a dry run and answers the limit\'s verdict', function (): void {
    ['secret' => $secret, 'spy' => $spy] = refApiWorld(20000);
    $order = refApiOrder();

    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund?dryRun=true"), REF_API_BODY, apiHeaders($secret))
        ->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('moneyLimit.allowed', true)->assertJsonPath('moneyLimit.requestedCents', 11900);

    expect($spy->refunds)->toBe([])->and(ApiTokenMoneyMovement::query()->count())->toBe(0)
        ->and(CreditNote::withoutBrandScope()->count())->toBe(0)
        ->and(DB::table('audit_log_entries')->where('action', 'commerce.order.refunded')->count())->toBe(0);

    [, , $poor] = apiTokenFor(['commerce.issue-refunds']);
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund?dryRun=true"), REF_API_BODY, apiHeaders($poor))->assertForbidden()->assertJsonPath('code', 'money_limit_exceeded');
});

it('answers 409 for the same refund asked again after an unclear outcome, and 422 once it is recorded', function (): void {
    ['secret' => $secret, 'spy' => $spy] = refApiWorld(50000);
    $order = refApiOrder();

    // The provider call fails in a way that leaves open whether money moved: the room stays held.
    $spy->unclear = true;
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), REF_API_BODY, apiHeaders($secret))->assertStatus(422);
    expect(ApiTokenMoneyMovement::query()->sole()->status)->toBe('reserved');

    $spy->unclear = false;
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), [...REF_API_BODY, 'reasonNote' => 'retry'], apiHeaders($secret))
        ->assertStatus(409)->assertJsonPath('code', 'money_movement_unclear');
    expect($spy->refunds)->toBe([])->and(ApiTokenMoneyMovement::query()->count())->toBe(1);

    // A refund that went through cannot be asked twice: the order is refunded, the Action refuses.
    $other = refApiOrder('30.00');
    $this->postJson(apiUrl("brands/sxlan/orders/{$other->id}:refund"), REF_API_BODY, apiHeaders($secret))->assertOk();
    $this->postJson(apiUrl("brands/sxlan/orders/{$other->id}:refund"), REF_API_BODY, apiHeaders($secret))->assertStatus(422);
    expect($spy->refunds)->toBe(['30.00']);
});

it('releases the room when the provider definitely refuses', function (): void {
    ['secret' => $secret, 'spy' => $spy] = refApiWorld(50000);
    $spy->refuse = true;
    $order = refApiOrder();

    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), REF_API_BODY, apiHeaders($secret))->assertStatus(422)->assertJsonValidationErrors(['order']);
    expect(ApiTokenMoneyMovement::query()->sole()->status)->toBe('released')->and($order->refresh()->status)->toBe(OrderStatus::Paid);

    $spy->refuse = false;
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), REF_API_BODY, apiHeaders($secret))->assertOk();
});

it('refuses without the capability and finds no order of another brand', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'other' => $other, 'spy' => $spy] = refApiWorld(50000);
    $order = refApiOrder();
    app(BrandContext::class)->set($other);
    $foreign = refApiOrder();
    app(BrandContext::class)->set($brand);

    [, , $none] = apiTokenFor(['commerce.view-orders'], ['money_limit_cents' => 50000]);
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), REF_API_BODY, apiHeaders($none))->assertForbidden();
    $this->postJson(apiUrl("brands/sxlan/orders/{$foreign->id}:refund"), REF_API_BODY, apiHeaders($secret))->assertNotFound();
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), ['reasonCode' => 'nonsense'], apiHeaders($secret))->assertStatus(422);
    expect($spy->refunds)->toBe([])->and($foreign->refresh()->status)->toBe(OrderStatus::Paid);
});
