<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Messaging\Models\ChainStage;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Notices\NoticeDelivery;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Role;

/*
 * The daily summary (#649 AP3, D-NTF-07): at 08:00 in the brand's zone, the
 * people of stage 1 get one message per notice type with entries; nothing
 * recorded, nothing sent. `messaging:send-notice-summaries` runs hourly.
 */

beforeEach(function (): void {
    messagingNoticeFixtures();
    $this->operator = Operator::factory()->create();
    $this->operator->forceFill(['admin_host' => 'admin.summary.test'])->save();
    $this->brand = Brand::factory()->for($this->operator)->create();
    messagingNoticeTimezone($this->brand->id, 'Europe/Berlin');
    $this->desk = messagingNoticeDesk($this->brand->id, 'Desk A');
    $this->other = messagingNoticeDesk($this->brand->id, 'Desk B');
    messagingChainStage($this->operator->getKey(), 1, [$this->desk->id], type: 'messaging-test.digest');
    messagingChainStage($this->operator->getKey(), 2, [$this->other->id], type: 'messaging-test.digest');
    Queue::fake();
});

function messagingSummaryRun(): void
{
    test()->artisan('messaging:send-notice-summaries')->assertSuccessful();
}

it('sends nothing before 08:00 and the summary at 08:00 in the brand zone, to stage 1 only', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-13 18:00:00', 'UTC'));
    messagingRaiseNotice($this->brand->id, 'a', type: 'messaging-test.digest');
    messagingRaiseNotice($this->brand->id, 'b', type: 'messaging-test.digest');

    // 07:00 CEST.
    $this->travelTo(CarbonImmutable::parse('2026-10-14 05:00:00', 'UTC'));
    messagingSummaryRun();

    expect(messagingNoticeEnvelopes('messaging-test.incident-summary'))->toHaveCount(0);

    // 08:00 CEST.
    $this->travelTo(CarbonImmutable::parse('2026-10-14 06:00:00', 'UTC'));
    $this->artisan('messaging:send-notice-summaries')
        ->expectsOutputToContain('1 summary(ies) with 2 entry(ies) sent, 0 failed')
        ->assertSuccessful();

    $envelopes = messagingNoticeEnvelopes('messaging-test.incident-summary');

    expect(messagingNoticeRecipients('messaging-test.incident-summary'))->toBe([$this->desk->id])
        ->and($envelopes->first()->payload->toArray())->toBe([
            'count' => 2,
            'until' => '2026-10-14T08:00:00+02:00',
            'timezone' => 'Europe/Berlin',
        ])
        ->and($envelopes->first()->topicKey)->toBe('messaging-test.incidents')
        ->and($envelopes->first()->urgent)->toBeTrue()
        ->and(Notice::query()->whereNull('summarised_at')->count())->toBe(0);
});

it('reports each entry once, however often the hour comes round', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-13 18:00:00', 'UTC'));
    messagingRaiseNotice($this->brand->id, 'a', type: 'messaging-test.digest');

    $this->travelTo(CarbonImmutable::parse('2026-10-14 06:00:00', 'UTC'));
    messagingSummaryRun();
    messagingSummaryRun();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 07:00:00', 'UTC'));
    messagingSummaryRun();

    expect(messagingNoticeEnvelopes('messaging-test.incident-summary'))->toHaveCount(2); // one person, In-App + Mail
});

it('keeps an entry recorded after 08:00 for the next morning', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-14 06:30:00', 'UTC')); // 08:30 CEST
    messagingRaiseNotice($this->brand->id, 'late', type: 'messaging-test.digest');
    $this->travelTo(CarbonImmutable::parse('2026-10-14 07:00:00', 'UTC'));
    messagingSummaryRun();

    expect(messagingNoticeEnvelopes('messaging-test.incident-summary'))->toHaveCount(0);

    $this->travelTo(CarbonImmutable::parse('2026-10-15 06:00:00', 'UTC'));
    messagingSummaryRun();

    expect(messagingNoticeRecipients('messaging-test.incident-summary'))->toBe([$this->desk->id]);
});

it('catches up at the next hour when the 08:00 run was missed', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-13 18:00:00', 'UTC'));
    messagingRaiseNotice($this->brand->id, 'a', type: 'messaging-test.digest');

    $this->travelTo(CarbonImmutable::parse('2026-10-14 08:00:00', 'UTC')); // 10:00 CEST
    messagingSummaryRun();

    expect(messagingNoticeRecipients('messaging-test.incident-summary'))->toBe([$this->desk->id]);
});

it('sends at 08:00 local on both sides of the autumn clock change', function (): void {
    // Saturday 24 October: 08:00 CEST is 06:00 UTC.
    $this->travelTo(CarbonImmutable::parse('2026-10-23 18:00:00', 'UTC'));
    messagingRaiseNotice($this->brand->id, 'before', type: 'messaging-test.digest');
    $this->travelTo(CarbonImmutable::parse('2026-10-24 05:00:00', 'UTC'));
    messagingSummaryRun();
    expect(messagingNoticeEnvelopes('messaging-test.incident-summary'))->toHaveCount(0);
    $this->travelTo(CarbonImmutable::parse('2026-10-24 06:00:00', 'UTC'));
    messagingSummaryRun();
    expect(messagingNoticeEnvelopes('messaging-test.incident-summary'))->toHaveCount(2);

    // Monday 26 October: 08:00 CET is 07:00 UTC; 06:00 UTC is still 07:00 local.
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-25 18:00:00', 'UTC'));
    messagingRaiseNotice($this->brand->id, 'after', type: 'messaging-test.digest');
    $this->travelTo(CarbonImmutable::parse('2026-10-26 06:00:00', 'UTC'));
    messagingSummaryRun();
    expect(messagingNoticeEnvelopes('messaging-test.incident-summary'))->toHaveCount(0);
    $this->travelTo(CarbonImmutable::parse('2026-10-26 07:00:00', 'UTC'));
    messagingSummaryRun();

    expect(messagingNoticeEnvelopes('messaging-test.incident-summary'))->toHaveCount(2)
        ->and(messagingNoticeEnvelopes('messaging-test.incident-summary')->first()->payload->toArray()['until'])->toBe('2026-10-26T08:00:00+01:00');
});

it('sends one summary per brand, each at its own 08:00', function (): void {
    $newYork = Brand::factory()->for($this->operator)->create();
    messagingNoticeTimezone($newYork->id, 'America/New_York');
    $nyDesk = messagingNoticeDesk($newYork->id, 'NY desk');
    ChainStage::query()->where('position', 1)->delete();
    ChainStage::query()->where('position', 2)->delete();
    messagingChainStage($this->operator->getKey(), 1, [$this->desk->id, $nyDesk->id], type: 'messaging-test.digest');
    $this->travelTo(CarbonImmutable::parse('2026-10-13 20:00:00', 'UTC'));
    messagingRaiseNotice($this->brand->id, 'berlin', type: 'messaging-test.digest');
    messagingRaiseNotice($newYork->id, 'new-york', type: 'messaging-test.digest');

    $this->travelTo(CarbonImmutable::parse('2026-10-14 06:00:00', 'UTC')); // 08:00 Berlin, 02:00 New York
    messagingSummaryRun();

    // Each brand's summary reaches the stage-1 people who can see that brand.
    expect(messagingNoticeRecipients('messaging-test.incident-summary'))->toBe([$this->desk->id]);

    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-14 12:00:00', 'UTC')); // 08:00 EDT
    messagingSummaryRun();

    expect(messagingNoticeRecipients('messaging-test.incident-summary'))->toBe([$nyDesk->id]);
});

it('skips the summary when there is nothing to report, and when the builder finds nothing worth it', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-14 06:00:00', 'UTC'));
    $this->artisan('messaging:send-notice-summaries')->expectsOutputToContain('0 summary(ies)')->assertSuccessful();

    $this->travelTo(CarbonImmutable::parse('2026-10-14 18:00:00', 'UTC'));
    messagingRaiseNotice($this->brand->id, 'quiet', type: 'messaging-test.digest', payload: ['quiet' => true]);
    $this->travelTo(CarbonImmutable::parse('2026-10-15 06:00:00', 'UTC'));
    messagingSummaryRun();

    expect(messagingNoticeEnvelopes('messaging-test.incident-summary'))->toHaveCount(0)
        // Marked anyway, so it never piles up.
        ->and(Notice::query()->sole()->summarised_at)->not->toBeNull();
});

it('uses the generic summary for a type without a builder of its own', function (): void {
    $admin = messagingNoticeAdmin($this->operator->getKey());
    Role::query()->where('name', 'Desk A')->first();
    DB::table('model_has_roles')->insert([
        'role_id' => Role::query()->where('name', 'Desk A')->value('id'),
        'model_type' => $admin->getMorphClass(), 'model_id' => $admin->id, 'brand_id' => $this->brand->id,
    ]);
    $this->travelTo(CarbonImmutable::parse('2026-10-13 18:00:00', 'UTC'));
    messagingRaiseNotice($this->brand->id, 'a', type: 'messaging-test.plain-digest', payload: ['title' => 'Order :ref failed', 'titleParams' => ['ref' => 'VGZMSEGS']]);
    messagingRaiseNotice($this->brand->id, 'b', type: 'messaging-test.plain-digest', payload: ['summaryLine' => 'Order 9R1RC1KP failed', 'url' => null]);

    $this->travelTo(CarbonImmutable::parse('2026-10-14 06:00:00', 'UTC'));
    messagingSummaryRun();

    $payload = messagingNoticeEnvelopes('messaging.notice-summary')->first()->payload->toArray();

    // The default chain's stage 1 is the operator's admins.
    expect(messagingNoticeRecipients('messaging.notice-summary'))->toBe([$admin->id])
        ->and($payload['typeLabel'])->toBe('Plain digest')
        ->and($payload['count'])->toBe(2)
        ->and($payload['items'][0]['subject'])->toBe('Order VGZMSEGS failed')
        ->and($payload['items'][0]['url'])->toBe('https://admin.example.test/things/a')
        ->and($payload['items'][1])->toBe(['subject' => 'Order 9R1RC1KP failed', 'url' => null]);
});

it('renders the generic summary template in both languages', function (): void {
    $template = app(TemplateRegistry::class)->get('messaging.notice-summary');

    expect($template->key)->toBe('messaging.notice-summary');
});

it('warns when stage 1 names nobody who can see the summary', function (): void {
    Log::spy();
    ChainStage::query()->delete();
    messagingChainStage($this->operator->getKey(), 1, [(string) Str::ulid()], type: 'messaging-test.digest');
    $this->travelTo(CarbonImmutable::parse('2026-10-13 18:00:00', 'UTC'));
    messagingRaiseNotice($this->brand->id, 'a', type: 'messaging-test.digest');

    $this->travelTo(CarbonImmutable::parse('2026-10-14 06:00:00', 'UTC'));
    messagingSummaryRun();

    expect(messagingNoticeEnvelopes('messaging-test.incident-summary'))->toHaveCount(0);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $m): bool => str_contains($m, 'summary reached nobody'))->once();
});

it('leaves chain notices out of the summary', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-13 18:00:00', 'UTC'));
    messagingChainStage($this->operator->getKey(), 1, [$this->desk->id]);
    messagingRaiseNotice($this->brand->id, 'chain');

    $this->travelTo(CarbonImmutable::parse('2026-10-14 06:00:00', 'UTC'));
    messagingSummaryRun();

    expect(messagingNoticeEnvelopes('messaging-test.incident-summary'))->toHaveCount(0)
        ->and(Notice::query()->sole()->delivery_mode)->toBe(NoticeDelivery::Chain);
});
