<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Messaging\Actions\RecordBounce;
use Konventix\Messaging\Bounces\BounceKind;
use Konventix\Messaging\Bounces\Classification;
use Konventix\Messaging\Bounces\RecordedBounce;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Events\MessageBounced;
use Konventix\Messaging\Models\MailBounce;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Suppression;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;

/**
 * #562 §7.4: record, then act outside the transaction (D16). `recordBounce*`
 * helpers are scoped to this file (.ai/rules/tests.md).
 *
 * @param  array<string, mixed>  $attributes
 */
function recordBounceDelivery(Brand $brand, array $attributes = []): MessageRecord
{
    $record = MessageRecord::factory()->sent()->make(['recipient_email' => 'gone@example.test', ...$attributes]);
    $record->brand_id = $brand->getKey();
    $record->save();

    return $record;
}

function recordBounceRun(MessageRecord $record, BounceKind $kind, ?string $key = null, ?CarbonImmutable $at = null): RecordedBounce
{
    $classification = new Classification(
        kind: $kind,
        source: 'dsn',
        statusCode: $kind === BounceKind::Hard ? '5.1.1' : '4.2.2',
        diagnostic: $kind === BounceKind::Hard ? 'smtp; 550 5.1.1 user unknown' : 'smtp; 452 4.2.2 mailbox full',
    );

    return app(ActionDispatcher::class)
        ->as(Actor::system('messaging:bounces'))
        ->dispatch(RecordBounce::class, $record, $classification, $key ?? hash('sha256', (string) Str::ulid()), 'operator', $at ?? now()->toImmutable());
}

it('records a hard bounce, marks the delivery bounced and suppresses the address it was sent to', function (): void {
    Event::fake([MessageBounced::class]);
    $brand = Brand::factory()->create();
    $record = recordBounceDelivery($brand, ['recipient_email' => 'Gone@Example.test']);

    $result = recordBounceRun($record, BounceKind::Hard);

    $suppression = Suppression::withoutBrandScope()->sole();
    $fresh = $record->fresh();

    expect($result->inserted)->toBeTrue()
        ->and($result->bounce->address)->toBe('Gone@Example.test')
        ->and($result->bounce->kind)->toBe('hard')
        ->and($result->bounce->status_code)->toBe('5.1.1')
        ->and($result->bounce->mailbox)->toBe('operator')
        ->and($result->bounce->suppression_id)->toBe($suppression->getKey())
        ->and($suppression->email)->toBe('Gone@Example.test')
        ->and($suppression->reason_code)->toBe('hard_bounce')
        ->and($fresh->status)->toBe(MessageStatus::Bounced)
        ->and($fresh->status_reason)->toBe('hard_bounce')
        ->and($fresh->sent_at)->not->toBeNull();

    Event::assertDispatchedTimes(MessageBounced::class, 1);
    Event::assertDispatched(MessageBounced::class, fn (MessageBounced $event): bool => $event->messageId === $record->getKey()
        && $event->brandId === $brand->getKey()
        && $event->bounceType === 'hard'
        && $event->statusCode === '5.1.1');
});

it('records a bounce key once and announces it once', function (): void {
    Event::fake([MessageBounced::class]);
    $record = recordBounceDelivery(Brand::factory()->create());

    recordBounceRun($record, BounceKind::Hard, 'same-key');
    $again = recordBounceRun($record, BounceKind::Hard, 'same-key');

    expect($again->inserted)->toBeFalse()
        ->and(MailBounce::withoutBrandScope()->count())->toBe(1)
        ->and(Suppression::withoutBrandScope()->count())->toBe(1);
    Event::assertDispatchedTimes(MessageBounced::class, 1);
});

it('re-runs a missing effect for a bounce recorded earlier', function (): void {
    $brand = Brand::factory()->create();
    $record = recordBounceDelivery($brand);
    $earlier = MailBounce::factory()->make([
        'message_id' => $record->getKey(),
        'address' => 'gone@example.test',
        'bounce_key' => 'crashed-before-the-effect',
        'suppression_id' => null,
    ]);
    $earlier->brand_id = $brand->getKey();
    $earlier->save();

    $result = recordBounceRun($record, BounceKind::Hard, 'crashed-before-the-effect');

    expect($result->inserted)->toBeFalse()
        ->and($result->bounce->suppression_id)->toBe(Suppression::withoutBrandScope()->sole()->getKey());
});

it('suppresses on the third soft bounce of three deliveries within seven days', function (): void {
    $brand = Brand::factory()->create();
    [$a, $b, $c] = [recordBounceDelivery($brand), recordBounceDelivery($brand), recordBounceDelivery($brand)];

    recordBounceRun($a, BounceKind::Soft, at: now()->subDays(3)->toImmutable());
    recordBounceRun($b, BounceKind::Soft, at: now()->subDays(2)->toImmutable());

    expect(Suppression::withoutBrandScope()->count())->toBe(0)
        ->and($a->fresh()->status_reason)->toBe('soft_bounce');

    $third = recordBounceRun($c, BounceKind::Soft);

    $suppression = Suppression::withoutBrandScope()->sole();
    expect($suppression->reason_code)->toBe('soft_bounce_repeated')
        ->and($third->bounce->suppression_id)->toBe($suppression->getKey());
});

it('counts soft bounces only from after the latest lift of that address', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-27 12:00:00', 'UTC'));
    $brand = Brand::factory()->create();
    $soft = function () use ($brand): void {
        recordBounceRun(recordBounceDelivery($brand), BounceKind::Soft);
        $this->travel(1)->minutes();
    };

    $soft();
    $soft();
    $soft();
    Suppression::withoutBrandScope()->sole()->forceFill(['lifted_at' => now()])->save();
    $this->travel(1)->minutes();

    $soft();
    expect(Suppression::withoutBrandScope()->whereNull('lifted_at')->count())->toBe(0);

    $soft();
    $soft();
    expect(Suppression::withoutBrandScope()->whereNull('lifted_at')->sole()->reason_code)->toBe('soft_bounce_repeated');
});

it('counts two soft bounces for one delivery once', function (): void {
    $brand = Brand::factory()->create();
    [$a, $b] = [recordBounceDelivery($brand), recordBounceDelivery($brand)];

    recordBounceRun($a, BounceKind::Soft, 'dsn-one');
    recordBounceRun($a, BounceKind::Soft, 'dsn-two');
    recordBounceRun($b, BounceKind::Soft);

    expect(Suppression::withoutBrandScope()->count())->toBe(0);
});

it('does not suppress soft bounces spread over more than seven days', function (): void {
    $brand = Brand::factory()->create();
    [$a, $b, $c] = [recordBounceDelivery($brand), recordBounceDelivery($brand), recordBounceDelivery($brand)];

    recordBounceRun($a, BounceKind::Soft, at: now()->subDays(10)->toImmutable());
    recordBounceRun($b, BounceKind::Soft, at: now()->subDays(9)->toImmutable());
    recordBounceRun($c, BounceKind::Soft);

    expect(Suppression::withoutBrandScope()->count())->toBe(0);
});

it('refines only a sent delivery and never lowers a hard bounce to a soft one', function (): void {
    $brand = Brand::factory()->create();
    $failed = recordBounceDelivery($brand, ['status' => MessageStatus::Failed, 'sent_at' => null, 'failed_at' => now()]);
    $softThenHard = recordBounceDelivery($brand, ['recipient_email' => 'one@example.test']);
    $hardThenSoft = recordBounceDelivery($brand, ['recipient_email' => 'two@example.test']);

    recordBounceRun($failed, BounceKind::Hard);
    recordBounceRun($softThenHard, BounceKind::Soft);
    recordBounceRun($softThenHard, BounceKind::Hard);
    recordBounceRun($hardThenSoft, BounceKind::Hard);
    recordBounceRun($hardThenSoft, BounceKind::Soft);

    expect($failed->fresh()->status)->toBe(MessageStatus::Failed)
        ->and($softThenHard->fresh()->status_reason)->toBe('hard_bounce')
        ->and($hardThenSoft->fresh()->status_reason)->toBe('hard_bounce');
});

it('links an operator\'s existing suppression instead of adding a second one', function (): void {
    $brand = Brand::factory()->create();
    $record = recordBounceDelivery($brand);
    $existing = Suppression::factory()->make(['email' => 'gone@example.test', 'reason_code' => 'operator']);
    $existing->brand_id = $brand->getKey();
    $existing->save();

    $result = recordBounceRun($record, BounceKind::Hard);

    expect(Suppression::withoutBrandScope()->count())->toBe(1)
        ->and($result->bounce->suppression_id)->toBe($existing->getKey())
        ->and($existing->fresh()->reason_code)->toBe('operator');
});

it('clamps a future received_at to now', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-27 12:00:00', 'UTC'));
    $record = recordBounceDelivery(Brand::factory()->create());

    $result = recordBounceRun($record, BounceKind::Soft, at: now()->addDays(2)->toImmutable());

    expect($result->bounce->received_at->toIso8601String())->toBe('2026-10-27T12:00:00+00:00');
});

it('counts bounces per brand and kind', function (): void {
    $brand = Brand::factory()->create(['slug' => 'rb-metrics']);

    recordBounceRun(recordBounceDelivery($brand), BounceKind::Hard);

    $rendered = (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());

    expect($rendered)->toContain('konventix_mail_bounces_total{brand="rb-metrics",kind="hard"} 1');
});

it('admits only a system actor', function (): void {
    $record = recordBounceDelivery(Brand::factory()->create());

    messagingAssertDenied(RecordBounce::class, $record, new Classification(BounceKind::Hard), 'denied-key', 'operator', now()->toImmutable());
});

it('answers a duplicate that slips past the lookup with the winning row, not an exception', function (): void {
    Event::fake([MessageBounced::class]);
    $brand = Brand::factory()->create();
    $record = recordBounceDelivery($brand);
    $winner = MailBounce::factory()->make(['message_id' => $record->getKey(), 'address' => 'gone@example.test', 'bounce_key' => 'raced-key']);
    $winner->brand_id = $brand->getKey();
    $winner->save();

    // The lookup misses once (as if the winner committed just after it); the unique index then refuses our insert.
    $missed = false;
    MailBounce::addGlobalScope('lookup-misses-once', function ($query) use (&$missed): void {
        if (! $missed) {
            $missed = true;
            $query->whereRaw('1 = 0');
        }
    });

    try {
        $result = recordBounceRun($record, BounceKind::Hard, 'raced-key');
    } finally {
        // Global scopes are static: leave none behind for the next test.
        $scopes = Model::getAllGlobalScopes();
        unset($scopes[MailBounce::class]['lookup-misses-once']);
        Model::setAllGlobalScopes($scopes);
    }

    expect(MailBounce::hasGlobalScope('lookup-misses-once'))->toBeFalse()
        ->and($result->inserted)->toBeFalse()
        ->and($result->bounce->getKey())->toBe($winner->getKey())
        ->and(MailBounce::withoutBrandScope()->count())->toBe(1);
    Event::assertNotDispatched(MessageBounced::class);
});

it('does not re-apply an effect for a bounce that already links a suppression', function (): void {
    $brand = Brand::factory()->create();
    $record = recordBounceDelivery($brand);
    $existing = MailBounce::factory()->make(['message_id' => $record->getKey(), 'address' => 'gone@example.test', 'bounce_key' => 'linked', 'suppression_id' => 'linked-elsewhere']);
    $existing->brand_id = $brand->getKey();
    $existing->save();

    recordBounceRun($record, BounceKind::Hard, 'linked');

    expect(Suppression::withoutBrandScope()->count())->toBe(0);
});

it('counts a soft bounce exactly seven days earlier inside the window', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-27 12:00:00', 'UTC'));
    $brand = Brand::factory()->create();
    [$a, $b, $c] = [recordBounceDelivery($brand), recordBounceDelivery($brand), recordBounceDelivery($brand)];

    recordBounceRun($a, BounceKind::Soft, at: now()->subDays(7)->toImmutable());
    recordBounceRun($b, BounceKind::Soft, at: now()->subDays(3)->toImmutable());
    recordBounceRun($c, BounceKind::Soft);

    expect(Suppression::withoutBrandScope()->count())->toBe(1);
});

it('caps a long diagnostic at 500 characters and requires a source', function (): void {
    $record = recordBounceDelivery(Brand::factory()->create());

    $result = app(ActionDispatcher::class)->as(Actor::system('messaging:bounces'))
        ->dispatch(RecordBounce::class, $record, new Classification(BounceKind::Soft, 'dsn', '4.2.2', str_repeat('x', 900)), 'long-diag', 'operator', now()->toImmutable());

    expect(mb_strlen((string) $result->bounce->diagnostic))->toBe(500);

    expect(fn () => app(ActionDispatcher::class)->as(Actor::system('messaging:bounces'))
        ->dispatch(RecordBounce::class, $record, new Classification(BounceKind::Soft), 'no-source', 'operator', now()->toImmutable()))
        ->toThrow(InvalidArgumentException::class);
});
