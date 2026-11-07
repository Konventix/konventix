<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Exceptions\OrderRefusedException;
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
use Konventix\Platform\Money\MoneyLimit;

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

    public string $unclearText = 'connection reset';

    /** Runs once the provider has "paid", before the answer returns: what goes wrong after the money. */
    public ?Closure $afterPaid = null;

    public function markOrderPaid(string $accountId, Order $order, string $amountPaid, string $currency, string $settlementMethod): Order
    {
        return $order;
    }

    public function refund(string $accountId, Order $order, string $amount, string $currency): ?string
    {
        if ($this->unclear) {
            throw new RuntimeException($this->unclearText);
        }

        if ($this->refuse) {
            throw ProviderRefusedRefundException::refused('spy', 'no');
        }

        $this->refunds[] = $amount;

        if ($this->afterPaid !== null) {
            ($this->afterPaid)();
        }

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

it('answers 409 when the provider outcome is unclear, 409 again for the same refund, and 422 once it is recorded', function (): void {
    ['secret' => $secret, 'spy' => $spy] = refApiWorld(50000);
    $order = refApiOrder();

    // The provider call fails in a way that leaves open whether money moved: the room stays held.
    $spy->unclear = true;
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), REF_API_BODY, apiHeaders($secret))
        ->assertStatus(409)->assertJsonPath('code', 'money_movement_unclear')->assertDontSee('connection reset');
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

/**
 * #744 defect 3: `catch (RuntimeException)` used to answer 422 "invalid input"
 * with `getMessage()` for anything, a `QueryException` after the provider had
 * paid included, and idempotency stored that 422 for 24 hours.
 */
it('never puts the text of a failure into the answer, and answers 409 where the money may have moved', function (string $text): void {
    ['secret' => $secret, 'spy' => $spy] = refApiWorld(50000);
    $order = refApiOrder();
    $spy->unclear = true;
    $spy->unclearText = $text;

    $response = $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), REF_API_BODY, apiHeaders($secret));

    expect($response->status())->toBe(409)
        ->and($response->getContent())->not->toContain('hunter2')
        ->and($response->getContent())->not->toContain('SQLSTATE')
        ->and($response->json('code'))->toBe('money_movement_unclear')
        ->and($response->json('detail'))->toContain('may have gone through');
})->with(['SQLSTATE[08006] could not connect to server at 10.0.0.5 (password=hunter2)']);

it('answers 409, not 422, when the recording fails after the provider paid (a database error)', function (): void {
    ['secret' => $secret, 'spy' => $spy, 'token' => $token] = refApiWorld(50000);
    $order = refApiOrder();
    $headers = [...apiHeaders($secret), 'Idempotency-Key' => 'k-db'];

    DB::listen(function ($query): void {
        if (str_contains($query->sql, 'credit_notes') && str_starts_with(strtolower($query->sql), 'insert')) {
            throw new QueryException('pgsql', $query->sql, [], new Exception('SQLSTATE[08006] connection to 10.0.0.5 failed (password=hunter2)'));
        }
    });

    $response = $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), REF_API_BODY, $headers);

    expect($response->status())->toBe(409)
        ->and($response->getContent())->not->toContain('hunter2')
        ->and($response->getContent())->not->toContain('SQLSTATE')
        ->and($response->json('code'))->toBe('money_movement_unclear')
        // The provider paid once; the ledger keeps the room taken; nothing says "invalid input".
        ->and($spy->refunds)->toBe(['119.00'])
        ->and(ApiTokenMoneyMovement::query()->sole()->status)->toBe('confirmed')
        ->and(CreditNote::withoutBrandScope()->count())->toBe(0);

    // The stored answer a repeated key replays is the 409, not an "invalid input" 422.
    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), REF_API_BODY, $headers)->assertStatus(409)->assertJsonPath('code', 'money_movement_unclear');
    expect($spy->refunds)->toBe(['119.00']);
});

it('answers 409, not 422, when a domain check refuses only after the provider paid', function (): void {
    ['secret' => $secret, 'spy' => $spy] = refApiWorld(50000);
    $order = refApiOrder();
    // The credit note is refused only now, as another request might have used the invoice up: a domain refusal, but the money has moved.
    DB::listen(function ($query): void {
        if (str_contains($query->sql, 'credit_notes') && str_starts_with(strtolower($query->sql), 'insert')) {
            throw OrderRefusedException::because('Crediting 119.00 against invoice would exceed it.');
        }
    });

    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), REF_API_BODY, apiHeaders($secret))
        ->assertStatus(409)->assertJsonPath('code', 'money_movement_unclear');

    expect($spy->refunds)->toBe(['119.00']);
});

it('takes the ordinary 500 path, with no raw text, for a failure before the provider is asked', function (): void {
    ['secret' => $secret, 'spy' => $spy] = refApiWorld(50000);
    $order = refApiOrder();
    config(['app.debug' => false]);
    app()->bind(MoneyLimit::class, fn () => throw new RuntimeException('internal secret hunter2'));

    $response = $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), REF_API_BODY, apiHeaders($secret));

    expect($response->status())->toBe(500)
        ->and($response->getContent())->not->toContain('hunter2')
        ->and($spy->refunds)->toBe([]);
});

it('still answers 422 with its own sentence for the Action\'s domain refusals', function (): void {
    ['secret' => $secret] = refApiWorld(50000);
    $order = refApiOrder();
    $order->forceFill(['status' => OrderStatus::Pending])->save();

    $this->postJson(apiUrl("brands/sxlan/orders/{$order->id}:refund"), REF_API_BODY, apiHeaders($secret))
        ->assertStatus(422)->assertJsonValidationErrors(['order']);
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
