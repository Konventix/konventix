<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Listeners\NotifyOperatorsOnOrderSettlementDeferred;
use Konventix\Commerce\Models\Order;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;

/**
 * #359: a new bank-transfer order tells the brand's shop operators once, on
 * the `commerce.operations` topic. Helpers are prefixed (Pest helpers are
 * process-global).
 */
function deferredNoticeOperator(string $brandId): User
{
    PermissionModel::query()->firstOrCreate(['name' => 'commerce.manage-products', 'guard_name' => 'web']);

    $role = Role::query()->create(['name' => 'Deferred Notice Manager', 'guard_name' => 'web', 'brand_id' => $brandId]);
    $role->givePermissionTo(['commerce.manage-products']);

    $user = User::factory()->create(['locale' => 'de']);

    event(new UserRegistered(
        userId: $user->id,
        brandId: $brandId,
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        locale: 'de',
        registeredAt: now()->toIso8601String(),
    ));

    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
        'brand_id' => $brandId,
    ]);

    return $user;
}

function deferredNoticeEvent(Order $order, string $provider, ?string $dueOn): OrderSettlementDeferred
{
    return new OrderSettlementDeferred(
        orderId: $order->id,
        brandId: $order->brand_id,
        settlesType: 'cart',
        settlesId: (string) Str::ulid(),
        provider: $provider,
        settlementAccountId: (string) Str::ulid(),
        dueOn: $dueOn,
    );
}

it('tells the brand operators once about a new bank-transfer order', function (): void {
    $brand = $this->withBrand();
    $operator = deferredNoticeOperator($brand->id);
    Queue::fake();

    $order = Order::factory()->create(['settles_type' => 'cart']);
    $event = deferredNoticeEvent($order, 'bank_transfer', '2031-05-20');
    $listener = app(NotifyOperatorsOnOrderSettlementDeferred::class);

    $listener->handle($event);
    $listener->handle($event);

    $jobs = Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.operations-notice',
    );

    // One notice is delivered on both channels (mail + in-app), once.
    expect($jobs)->toHaveCount(2)
        ->and($jobs->pluck('message.channel')->sort()->values()->all())->toBe(['in_app', 'mail']);

    $message = $jobs->first()->message;
    $payload = $message->payload->toArray();

    expect($message->recipientId)->toBe($operator->id)
        ->and($message->topicKey)->toBe('commerce.operations')
        ->and($payload['kind'])->toBe('deferred-order-placed')
        ->and($payload['title'])->toContain(strtoupper(substr($order->id, -8)))
        ->and($payload['title'])->toContain('20.05.2031')
        ->and($payload['title'])->toStartWith('Neue Vorkasse-Bestellung');
});

it('does not announce an on-site deferral', function (): void {
    $brand = $this->withBrand();
    deferredNoticeOperator($brand->id);
    Queue::fake();

    $order = Order::factory()->create(['settles_type' => 'cart']);

    app(NotifyOperatorsOnOrderSettlementDeferred::class)->handle(deferredNoticeEvent($order, 'on_site', null));

    Queue::assertNotPushed(SendQueuedMessage::class);
});

it('remembers the notice on the persistent store, so a cache flush cannot repeat it', function (): void {
    // A store of its own, so a marker landing on the default store instead
    // cannot pass for one on the persistent store (both are `array` in the suite).
    config([
        'cache.stores.deferred-notice-persistent-probe' => ['driver' => 'array'],
        'cache.persistent_store' => 'deferred-notice-persistent-probe',
    ]);

    $brand = $this->withBrand();
    deferredNoticeOperator($brand->id);
    Queue::fake();

    $order = Order::factory()->create(['settles_type' => 'cart']);
    $event = deferredNoticeEvent($order, 'bank_transfer', '2031-05-20');
    $listener = app(NotifyOperatorsOnOrderSettlementDeferred::class);

    $listener->handle($event);

    expect(Cache::store('deferred-notice-persistent-probe')->has('commerce:deferred-order-notice:'.$order->id))->toBeTrue()
        ->and(Cache::has('commerce:deferred-order-notice:'.$order->id))->toBeFalse();

    // An eviction or `cache:clear` on the default store, then a redelivery.
    Cache::flush();
    $listener->handle($event);

    // Mail and in-app, once: the redelivery after the flush sent nothing.
    expect(Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.operations-notice',
    ))->toHaveCount(2);
});
