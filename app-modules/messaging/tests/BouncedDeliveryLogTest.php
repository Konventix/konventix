<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Models\MailBounce;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Suppression;
use Konventix\Messaging\Queries\MailBouncesQuery;
use Konventix\Messaging\Queries\MailsSentQuery;
use Konventix\Messaging\Sending\SummariseMailWave;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * #562 A10 / D30: a bounced mail is still a sent mail, shown as "Bounced"
 * with its bounces on the detail page. `bouncedLog*` helpers are scoped to
 * this file.
 */
function bouncedLogOperator(): Operator
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.bounce-log.test'])->save();

    return $operator;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function bouncedLogBounce(Brand $brand, MessageRecord $record, array $attributes = []): MailBounce
{
    $bounce = MailBounce::factory()->make(['message_id' => $record->getKey(), 'address' => $record->recipient_email, ...$attributes]);
    $bounce->brand_id = $brand->getKey();
    $bounce->save();

    return $bounce;
}

it('counts bounced mail as sent in the dashboard count and the wave summary', function (): void {
    $brand = Brand::factory()->create();
    foreach ([MessageStatus::Sent, MessageStatus::Bounced, MessageStatus::Failed] as $status) {
        $record = MessageRecord::factory()->make([
            'status' => $status,
            'sent_at' => $status === MessageStatus::Failed ? null : now(),
            'correlation_key' => 'entry:wave',
            'channel' => Channel::Mail,
        ]);
        $record->brand_id = $brand->getKey();
        $record->save();
    }

    $sent = (new MailsSentQuery)->for(Actor::system('messaging:test'), [(string) $brand->getKey()])->count();
    $wave = app(SummariseMailWave::class)->handle((string) $brand->getKey(), 'entry:wave', CarbonImmutable::now());

    expect($sent)->toBe(2)
        ->and($wave->sent)->toBe(2)
        ->and($wave->failed)->toBe(1)
        ->and($wave->total)->toBe(3);
});

it('offers the bounced status in the log filter', function (): void {
    $operator = bouncedLogOperator();
    $reader = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.view-message-log']);

    $this->actingAs($reader)->get('http://admin.bounce-log.test/admin/messages')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('statuses', fn ($statuses): bool => collect($statuses)->contains('bounced')));
});

it('shows the newest five bounces of a message with their suppression state', function (): void {
    $operator = bouncedLogOperator();
    $brand = Brand::factory()->for($operator)->create();
    $record = messagingSentDelivery($brand);
    $suppression = Suppression::factory()->make(['email' => $record->recipient_email]);
    $suppression->brand_id = $brand->getKey();
    $suppression->save();

    foreach (range(1, 6) as $day) {
        bouncedLogBounce($brand, $record, ['received_at' => now()->subDays(7 - $day), 'kind' => 'soft', 'status_code' => '4.2.'.$day]);
    }
    bouncedLogBounce($brand, $record, ['received_at' => now(), 'suppression_id' => $suppression->getKey(), 'diagnostic' => 'smtp; 550 5.1.1 user unknown']);

    $withList = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.view-message-log', 'messaging.manage-suppression-list']);
    $withoutList = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.view-message-log']);
    $url = 'http://admin.bounce-log.test/admin/messages/'.$record->getKey();

    $this->actingAs($withList)->get($url)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/messages/Show')
            ->has('message.bounces', 5)
            ->where('message.bounces.0.kind', 'hard')
            ->where('message.bounces.0.diagnostic', 'smtp; 550 5.1.1 user unknown')
            ->where('message.bounces.0.suppression', 'live')
            ->where('message.bounces.1.suppression', null)
            ->where('message.canOpenSuppressionList', true));

    app()->forgetScopedInstances();

    $this->actingAs($withoutList)->get($url)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('message.canOpenSuppressionList', false));
});

it('reads bounces only within the console scope, and nothing on a guest scope', function (): void {
    $operator = bouncedLogOperator();
    $a = Brand::factory()->for($operator)->create(['slug' => 'bl-a']);
    $b = Brand::factory()->for($operator)->create(['slug' => 'bl-b']);
    bouncedLogBounce($a, messagingSentDelivery($a));
    bouncedLogBounce($b, messagingSentDelivery($b));
    $person = Actor::fromPrincipal(brandConsoleUser($a, ['platform.access-admin', 'messaging.view-message-log']));

    app(ConsoleScope::class)->resolve($operator, null);
    expect((new MailBouncesQuery)->for($person)->count())->toBe(0);

    expect((new MailBouncesQuery)->for(Actor::system('messaging:test'), [(string) $b->getKey()])->count())->toBe(1)
        ->and((new MailBouncesQuery)->for(Actor::system('messaging:test'))->count())->toBe(2);
});
