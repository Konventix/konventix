<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Competition\Actions\CallToPlay;
use Konventix\Competition\Actions\CheckInEntrant;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Enums\CheckInMode;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\EventSummary;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Messaging\Channels\PushDeliveryReport;
use Konventix\Messaging\Contracts\PushSender;
use Konventix\Messaging\Data\PushMessageData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\NotificationPreference;
use Konventix\Messaging\Models\PushSubscription;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Models\BrandDomain;

/**
 * #433: the roster notices went out without a topic, which Messaging reads as
 * "mail only, no preference gate" — so a match call never reached push or the
 * bell. They now go through `competition.matches` and `competition.entries`,
 * carrying the page they point at.
 *
 * These run the real `SendMessage` (the other notice tests swap it for a
 * recorder), so the assertions are on the log rows each channel wrote.
 */
function topicsTestRecipient(string $userId, string $brandId): void
{
    event(new UserRegistered(
        userId: $userId,
        brandId: $brandId,
        email: Str::lower(Str::random(8)).'@example.test',
        displayName: 'Erika',
        username: Str::lower(Str::random(8)),
        locale: 'en',
        registeredAt: now()->toIso8601String(),
    ));

    PushSubscription::factory()->create(['recipient_id' => $userId]);
}

/** @return list<string> the channels a user's rows for one template went out on */
function topicsTestChannels(string $userId, string $templateKey): array
{
    $channels = MessageRecord::withoutBrandScope()
        ->where('recipient_id', $userId)
        ->where('template_key', $templateKey)
        ->get()
        ->map(fn (MessageRecord $row): string => $row->channel->value)
        ->all();

    sort($channels);

    return $channels;
}

beforeEach(function (): void {
    app()->instance(PushSender::class, new class implements PushSender
    {
        public function send(PushSubscription $subscription, PushMessageData $message): PushDeliveryReport
        {
            return new PushDeliveryReport(success: true, expired: false);
        }
    });
});

it('declares the three competition topics with their channels', function (): void {
    $topics = app(TopicRegistry::class);

    $matches = $topics->get('competition.matches');
    $entries = $topics->get('competition.entries');
    $ticketLost = $topics->get('competition.ticket-lost');

    expect($matches->label)->toBe('My matches')
        ->and($matches->defaultChannels)->toBe([Channel::InApp, Channel::Push, Channel::Mail])
        ->and($matches->suppressible)->toBeTrue()
        ->and($matches->digestable)->toBeFalse()
        ->and($entries->label)->toBe('My tournament entries')
        ->and($entries->defaultChannels)->toBe([Channel::InApp, Channel::Mail])
        ->and($entries->optInChannels)->toBe([Channel::Push])
        ->and($entries->suppressible)->toBeTrue()
        ->and($entries->digestable)->toBeFalse()
        // D-CMP-43: the system's withdrawal is transactional — the bell and
        // the mail, and nothing a preference can switch off.
        ->and($ticketLost->defaultChannels)->toBe([Channel::InApp, Channel::Mail])
        ->and($ticketLost->optInChannels)->toBe([])
        ->and($ticketLost->suppressible)->toBeFalse()
        ->and($ticketLost->digestable)->toBeFalse();
});

it('sends a call to play as in-app, push and mail, immediately, with the match page as its link', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    BrandDomain::factory()->create(['brand_id' => $brand->getKey(), 'host' => 'lan.topics.test', 'is_primary' => true]);
    [$competition, , $members] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Running]);
    $stage = competitionGeneratedStage($competition);
    competitionPublicEvent((string) $brand->getKey(), $competition->event_id);

    foreach ($members as $userId) {
        topicsTestRecipient($userId, (string) $brand->getKey());
    }

    app(CallToPlay::class)->handle($stage, null, null);

    $userId = array_values($members)[0];
    $rows = MessageRecord::withoutBrandScope()->where('recipient_id', $userId)->where('template_key', 'competition.call-to-play')->get();
    $slug = (string) EventSummary::withoutBrandScope()->where('event_id', $competition->event_id)->value('slug');

    expect(topicsTestChannels($userId, 'competition.call-to-play'))->toBe(['in_app', 'mail', 'push'])
        ->and($rows->pluck('topic_key')->unique()->all())->toBe(['competition.matches'])
        ->and($rows->every(fn (MessageRecord $row): bool => $row->urgent && $row->hold_until === null))->toBeTrue()
        ->and($rows->first()->payload['url'])
        ->toStartWith('http')
        ->toContain("/events/{$slug}/tournaments/{$competition->slug}/matches/");
});

it('sends no push for matches to a recipient who turned it off', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    BrandDomain::factory()->create(['brand_id' => $brand->getKey(), 'host' => 'lan.topics.test', 'is_primary' => true]);
    [$competition, , $members] = competitionFieldWithRosters(4, ['status' => CompetitionStatus::Running]);
    $stage = competitionGeneratedStage($competition);

    foreach ($members as $userId) {
        topicsTestRecipient($userId, (string) $brand->getKey());
    }

    $userId = array_values($members)[0];
    NotificationPreference::query()->create([
        'recipient_id' => $userId,
        'topic_key' => 'competition.matches',
        'channel' => Channel::Push,
        'enabled' => false,
    ]);

    app(CallToPlay::class)->handle($stage, null, null);

    // A declined channel is logged as suppressed, never queued to a device.
    $push = MessageRecord::withoutBrandScope()->where('recipient_id', $userId)->where('channel', 'push')->sole();

    expect($push->status)->toBe(MessageStatus::Suppressed)
        ->and(MessageRecord::withoutBrandScope()->where('recipient_id', $userId)->where('status', MessageStatus::Sent)->pluck('channel')->map(fn ($c) => $c->value)->all())
        ->not->toContain('push');
});

it('sends an entry notice to push only for a recipient who opted in', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    BrandDomain::factory()->create(['brand_id' => $brand->getKey(), 'host' => 'lan.topics.test', 'is_primary' => true]);

    $eventId = (string) Str::ulid();
    $competition = Competition::factory()->create([
        'event_id' => $eventId,
        'discipline_id' => Discipline::factory()->teamSize(2)->create()->getKey(),
        'check_in_mode' => CheckInMode::Desk,
    ]);

    competitionPublicEvent((string) $brand->getKey(), $eventId);
    $captain = competitionEligibleUser($eventId, (string) $brand->getKey());
    $mate = competitionEligibleUser($eventId, (string) $brand->getKey());
    $team = app(CreateTeam::class)->handle((string) $brand->getKey(), $eventId, 'Zwei', $captain);
    app(JoinTeamByCode::class)->handle((string) $brand->getKey(), $team->refresh()->invite_code, $mate);
    $entrant = app(EnterCompetition::class)->handle($competition, $team->refresh());

    topicsTestRecipient($captain, (string) $brand->getKey());
    topicsTestRecipient($mate, (string) $brand->getKey());
    NotificationPreference::query()->create([
        'recipient_id' => $mate,
        'topic_key' => 'competition.entries',
        'channel' => Channel::Push,
        'enabled' => true,
    ]);

    app(CheckInEntrant::class)->handle($entrant);

    $push = MessageRecord::withoutBrandScope()->where('recipient_id', $mate)->where('channel', 'push')->first();

    expect(topicsTestChannels($captain, 'competition.checked-in'))->toBe(['in_app', 'mail'])
        ->and(topicsTestChannels($mate, 'competition.checked-in'))->toBe(['in_app', 'mail', 'push'])
        ->and($push?->topic_key)->toBe('competition.entries')
        ->and($push?->payload['url'])->toEndWith("/tournaments/{$competition->slug}");
});

it('tells a player that a lost ticket took them out even when they switched the entry notices off', function (): void {
    // D-CMP-43 calls the system's withdrawal transactional (D-CMP-39): a
    // person who silenced `competition.entries` still hears it, on the bell
    // and by mail — while the entry confirmation the same preference covers
    // stays silenced.
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    BrandDomain::factory()->create(['brand_id' => $brand->getKey(), 'host' => 'lan.topics.test', 'is_primary' => true]);

    $eventId = (string) Str::ulid();
    competitionPublicEvent((string) $brand->getKey(), $eventId);
    $competition = Competition::factory()->create([
        'event_id' => $eventId,
        'discipline_id' => Discipline::factory()->teamSize(1)->create()->getKey(),
    ]);

    $player = (string) Str::ulid();
    $ticket = competitionTicket($eventId, (string) $brand->getKey(), $player);
    topicsTestRecipient($player, (string) $brand->getKey());

    foreach ([Channel::InApp, Channel::Mail] as $channel) {
        NotificationPreference::query()->create([
            'recipient_id' => $player,
            'topic_key' => 'competition.entries',
            'channel' => $channel,
            'enabled' => false,
        ]);
    }

    $team = app(CreateTeam::class)->handle((string) $brand->getKey(), $eventId, 'Solo', $player);
    app(EnterCompetition::class)->handle($competition, $team);

    competitionRevokeTicket($ticket);

    $withdrawn = MessageRecord::withoutBrandScope()
        ->where('recipient_id', $player)
        ->where('template_key', 'competition.entry-withdrawn-by-system')
        ->get();
    $confirmed = MessageRecord::withoutBrandScope()
        ->where('recipient_id', $player)
        ->where('template_key', 'competition.entry-confirmed')
        ->get();

    expect(topicsTestChannels($player, 'competition.entry-withdrawn-by-system'))->toBe(['in_app', 'mail'])
        ->and($withdrawn->pluck('topic_key')->unique()->all())->toBe(['competition.ticket-lost'])
        ->and($withdrawn->contains(fn (MessageRecord $row): bool => $row->status === MessageStatus::Suppressed))->toBeFalse()
        ->and($withdrawn->every(fn (MessageRecord $row): bool => $row->urgent))->toBeTrue()
        ->and($confirmed)->not->toBeEmpty()
        ->and($confirmed->every(fn (MessageRecord $row): bool => $row->status === MessageStatus::Suppressed))->toBeTrue();
});
