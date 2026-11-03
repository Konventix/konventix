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
 * #359: a new bank-transfer order is one `commerce.deferred-order-placed`
 * notice on Messaging's chains (#649 AP5), on the `commerce.operations`
 * topic: the operator's admins hear about it at once, the brand's shop
 * operators only if nobody acknowledges it (D-NTF-06). Helpers are prefixed
 * (Pest helpers are process-global).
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

it('raises one notice about a new bank-transfer order, which reaches the operator admins at once and not the shop operators', function (): void {
    $brand = $this->withBrand();
    // One payload for every stage, written in the brand's language.
    $brand->forceFill(['locale' => 'de'])->save();
    $shopOperator = deferredNoticeOperator($brand->id);
    $admin = commerceNoticeAdmin($brand->id, 'de');
    Queue::fake();

    $order = Order::factory()->create(['settles_type' => 'cart']);
    $event = deferredNoticeEvent($order, 'bank_transfer', '2031-05-20');
    $listener = app(NotifyOperatorsOnOrderSettlementDeferred::class);

    $listener->handle($event);
    $listener->handle($event);

    $notice = commerceRaisedNotices('commerce.deferred-order-placed')->sole();

    expect($notice->subject_type)->toBe('commerce.order')
        ->and($notice->subject_id)->toBe($order->id)
        ->and($notice->dedupe_key)->toBe('deferred-order-placed:'.$order->id);

    $jobs = Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.operations-notice',
    );

    // One notice is delivered on both channels (mail + in-app), once, to
    // stage 1 only.
    expect($jobs)->toHaveCount(2)
        ->and($jobs->pluck('message.channel')->sort()->values()->all())->toBe(['in_app', 'mail'])
        ->and(commerceNoticeRecipients())->toBe([$admin->id])
        ->and(commerceNoticeRecipients())->not->toContain($shopOperator->id);

    $message = $jobs->first()->message;
    $payload = $message->payload->toArray();

    expect($message->topicKey)->toBe('commerce.operations')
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

it('keeps a redelivered event one notice even after a cache flush', function (): void {
    // Before 0.37.0 an atomic key on the persistent cache store was the guard;
    // the notice's dedupe key in Messaging's table is now, which no eviction
    // or `cache:clear` touches.
    $brand = $this->withBrand();
    commerceNoticeAdmin($brand->id);
    Queue::fake();

    $order = Order::factory()->create(['settles_type' => 'cart']);
    $event = deferredNoticeEvent($order, 'bank_transfer', '2031-05-20');
    $listener = app(NotifyOperatorsOnOrderSettlementDeferred::class);

    $listener->handle($event);

    Cache::flush();
    $listener->handle($event);

    // Mail and in-app, once: the redelivery after the flush sent nothing.
    expect(commerceRaisedNotices('commerce.deferred-order-placed'))->toHaveCount(1)
        ->and(Queue::pushed(
            SendQueuedMessage::class,
            fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.operations-notice',
        ))->toHaveCount(2);
});
