<?php

declare(strict_types=1);

use Database\Seeders\Demo\LoadTestFixture;
use Illuminate\Support\Facades\Event as EventFacade;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Models\WaitingRoomSettings;
use Konventix\Commerce\WaitingRoom\WaitingRoomStore;
use Konventix\Event\Actions\CreateEvent;
use Konventix\Event\Actions\PublishEvent;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Laravel\Pennant\Feature;

/*
 * `konventix:load-test` (0.24.0 Task 13): the fixture, the reset between
 * tiers and the oversell report the dev load test runs on. Helper names are
 * prefixed `loadTest*` — Pest helpers are process-global (.ai/rules/tests.md).
 */

const LOAD_TEST_PASSWORD_FOR_TEST = 'load-test-password-1234';

function loadTestPrepareForTest(object $test, int $users = 2): Brand
{
    if (Operator::query()->count() === 0) {
        Operator::factory()->create();
    }

    $test->artisan('konventix:load-test', [
        'action' => 'prepare',
        '--domain' => 'loadtest.example.test',
        '--users' => $users,
        '--password' => LOAD_TEST_PASSWORD_FOR_TEST,
    ])->assertSuccessful();

    return Brand::query()->where('slug', 'loadtest')->sole();
}

/**
 * @template TReturn
 *
 * @param  callable(): TReturn  $callback
 * @return TReturn
 */
function loadTestInBrand(Brand $brand, callable $callback): mixed
{
    return app(BrandContext::class)->withBrand($brand, $callback);
}

it('never runs in production', function (): void {
    $this->app['env'] = 'production';

    $this->artisan('konventix:load-test', ['action' => 'prepare', '--domain' => 'loadtest.example.test', '--password' => LOAD_TEST_PASSWORD_FOR_TEST])
        ->expectsOutputToContain('never runs in production')
        ->assertFailed();

    expect(Brand::query()->where('slug', 'loadtest')->exists())->toBeFalse();
});

it('refuses a brand whose slug is not a load-test slug', function (): void {
    $brand = Brand::factory()->create(['slug' => 'sxlan']);

    foreach (['prepare', 'reset', 'report'] as $action) {
        $this->artisan('konventix:load-test', ['action' => $action, '--brand' => 'sxlan', '--password' => LOAD_TEST_PASSWORD_FOR_TEST])
            ->expectsOutputToContain('Refusing to touch brand sxlan')
            ->assertFailed();
    }

    expect(Feature::for($brand)->active('commerce:waiting-room'))->toBeFalse();
});

it('refuses a short password', function (): void {
    Operator::factory()->create();

    $this->artisan('konventix:load-test', ['action' => 'prepare', '--domain' => 'loadtest.example.test', '--password' => 'short'])
        ->assertFailed();
});

it('prepares the brand, its event, ticket, shop item, bank-transfer account and users, idempotently', function (): void {
    $brand = loadTestPrepareForTest($this, users: 3);

    expect($brand->domains()->value('host'))->toBe('loadtest.example.test')
        ->and(Feature::for($brand)->active('commerce:waiting-room'))->toBeTrue()
        ->and(WaitingRoomSettings::forBrand($brand->getKey())->admit_per_interval)->toBe(250);

    loadTestInBrand($brand, function (): void {
        $event = Event::query()->where('slug', LoadTestFixture::EVENT_SLUG)->sole();
        expect($event->state)->toBe(EventLifecycleState::Published);

        $type = RegistrationType::query()->where('name', LoadTestFixture::TYPE_NAME)->sole();
        $quota = Quota::query()->where('name', LoadTestFixture::QUOTA_NAME)->sole();
        expect($type->event_id)->toBe($event->getKey())
            ->and($type->quotas()->whereKey($quota->getKey())->exists())->toBeTrue();

        $product = Product::query()->where('slug', LoadTestFixture::PRODUCT_SLUG)->sole();
        expect($product->variants()->count())->toBe(1);

        expect(SettlementAccount::query()->where('provider', SettlementAccount::PROVIDER_BANK_TRANSFER)->count())->toBe(1);
    });

    $users = User::query()->where('email', 'like', LoadTestFixture::EMAIL_PATTERN)->get();
    expect($users)->toHaveCount(3)
        ->and($users->every(fn (User $user): bool => $user->email_verified_at !== null))->toBeTrue()
        ->and(Hash::check(LOAD_TEST_PASSWORD_FOR_TEST, (string) $users->first()->password))->toBeTrue()
        ->and(BrandMembership::withoutBrandScope()->where('brand_id', $brand->getKey())->whereIn('user_id', $users->modelKeys())->count())->toBe(3);

    // Topping up to four creates one more and duplicates nothing.
    loadTestPrepareForTest($this, users: 4);

    expect(User::query()->where('email', 'like', LoadTestFixture::EMAIL_PATTERN)->count())->toBe(4)
        ->and(Brand::query()->where('slug', 'loadtest')->count())->toBe(1)
        ->and(RegistrationType::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(1)
        ->and(Product::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(1)
        ->and(SettlementAccount::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(1);
});

it('resets only the load-test users\' rows, the fixture\'s counters and the brand\'s waiting room', function (): void {
    $brand = loadTestPrepareForTest($this);
    $otherBrand = Brand::factory()->create();
    $loadTestUser = User::query()->where('email', LoadTestFixture::email(1))->sole();
    $stranger = User::factory()->create();

    [$loadTestCart, $strangerCart, $registration, $order, $payment] = loadTestInBrand($brand, function () use ($loadTestUser, $stranger): array {
        $variant = Product::query()->where('slug', LoadTestFixture::PRODUCT_SLUG)->sole()->variants()->sole();
        $variant->forceFill(['stock_capacity' => 1, 'stock_consumed' => 1])->save();
        $type = RegistrationType::query()->where('name', LoadTestFixture::TYPE_NAME)->sole();
        Quota::query()->where('name', LoadTestFixture::QUOTA_NAME)->update(['consumed' => 1]);

        $loadTestCart = Cart::factory()->create(['payer_user_id' => $loadTestUser->getKey()]);
        CartLine::factory()->create(['cart_id' => $loadTestCart->getKey(), 'kind' => CartLineKind::Product, 'ref_id' => $variant->getKey()]);
        $strangerCart = Cart::factory()->create(['payer_user_id' => $stranger->getKey()]);

        $registration = Registration::factory()->create([
            'registration_type_id' => $type->getKey(),
            'event_id' => $type->event_id,
            'registrant_user_id' => $loadTestUser->getKey(),
        ]);

        $order = Order::factory()->create(['payer_user_id' => $loadTestUser->getKey()]);
        $payment = Payment::factory()->create(['order_id' => $order->getKey(), 'provider' => SettlementAccount::PROVIDER_BANK_TRANSFER]);

        return [$loadTestCart, $strangerCart, $registration, $order, $payment];
    });

    $store = app(WaitingRoomStore::class);
    $store->enqueue($brand->getKey(), 'ticket-load-test', '/shop', null);
    $store->enqueue($otherBrand->getKey(), 'ticket-elsewhere', '/shop', null);

    $this->artisan('konventix:load-test', ['action' => 'reset', '--quota' => 5, '--stock' => 7])->assertSuccessful();

    expect(Cart::withoutBrandScope()->whereKey($loadTestCart->getKey())->exists())->toBeFalse()
        ->and(CartLine::withoutBrandScope()->where('cart_id', $loadTestCart->getKey())->exists())->toBeFalse()
        ->and(Registration::withoutBrandScope()->whereKey($registration->getKey())->exists())->toBeFalse()
        ->and(Order::withoutBrandScope()->whereKey($order->getKey())->exists())->toBeFalse()
        ->and(Payment::withoutBrandScope()->whereKey($payment->getKey())->exists())->toBeFalse()
        ->and(Cart::withoutBrandScope()->whereKey($strangerCart->getKey())->exists())->toBeTrue();

    loadTestInBrand($brand, function (): void {
        $quota = Quota::query()->where('name', LoadTestFixture::QUOTA_NAME)->sole();
        $variant = Product::query()->where('slug', LoadTestFixture::PRODUCT_SLUG)->sole()->variants()->sole();

        expect([$quota->capacity, $quota->consumed])->toBe([5, 0])
            ->and([$variant->stock_capacity, $variant->stock_consumed])->toBe([7, 0]);
    });

    expect($store->depth($brand->getKey()))->toBe(0)
        ->and($store->depth($otherBrand->getKey()))->toBe(1);
});

it('reports sold against capacity and fails on an oversell', function (): void {
    $brand = loadTestPrepareForTest($this);
    $this->artisan('konventix:load-test', ['action' => 'reset', '--quota' => 1, '--stock' => 1])->assertSuccessful();

    $this->artisan('konventix:load-test', ['action' => 'report', '--json' => true])
        ->expectsOutputToContain('"oversold": false')
        ->assertSuccessful();

    loadTestInBrand($brand, function (): void {
        Product::query()->where('slug', LoadTestFixture::PRODUCT_SLUG)->sole()->variants()->sole()
            ->forceFill(['stock_consumed' => 2])->save();
    });

    $this->artisan('konventix:load-test', ['action' => 'report'])
        ->expectsOutputToContain('OVERSOLD')
        ->assertFailed();
});

it('creates and publishes the load-test event as the named load-test:fixture actor', function (): void {
    $actors = new ArrayObject;
    EventFacade::listen('eloquent.saved: '.Event::class, function () use ($actors): void {
        $actors->append(app(ActorContext::class)->current()?->id);
    });

    loadTestPrepareForTest($this);

    $injected = array_map(
        fn (ReflectionParameter $parameter): string => (string) $parameter->getType(),
        (new ReflectionClass(LoadTestFixture::class))->getConstructor()->getParameters(),
    );

    expect($actors->getArrayCopy())->toContain('load-test:fixture')
        ->and($injected)->not->toContain(CreateEvent::class)
        ->and($injected)->not->toContain(PublishEvent::class);
});
