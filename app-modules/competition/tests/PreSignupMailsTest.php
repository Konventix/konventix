<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\Competition\Actions\AddTeamMember;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\ExpressInterest;
use Konventix\Competition\Actions\FillIncompleteEntrant;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Actions\LeaveTeam;
use Konventix\Competition\Actions\RemindSignupClosing;
use Konventix\Competition\Data\EntrantNoticeData;
use Konventix\Competition\Data\SignupReminderData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionInterest;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * The mails of the pre-signup (D-CMP-43), all on `competition.entries`:
 * "entry confirmed" the moment an entry stands, "team complete"
 * (`competition.roster-filled`) when a short roster fills, and the reminder
 * a day before signup closes. "Withdrawn by the system" is registered and
 * not sent until the ticket lock (wave 2).
 *
 * Messaging's `SendMessage` is replaced by a recorder, so the test asserts
 * who was addressed with which template, topic and payload, and nothing
 * about delivery, which is Messaging's business.
 *
 * Helper names prefixed: Pest helpers are process-global (`.ai/rules/tests.md`).
 */

/**
 * Records every send request.
 *
 * @return ArrayObject<int, SendMessageRequest>
 */
function preSignupMailRecorder(): ArrayObject
{
    $sent = new ArrayObject;

    app()->instance(SendMessage::class, new class($sent)
    {
        /** @param  ArrayObject<int, SendMessageRequest>  $sent */
        public function __construct(private ArrayObject $sent) {}

        /** @return list<mixed> */
        public function handle(SendMessageRequest $request): array
        {
            $this->sent->append($request);

            return [];
        }
    });

    return $sent;
}

/**
 * The requests of one template, in send order.
 *
 * @param  ArrayObject<int, SendMessageRequest>  $sent
 * @return list<SendMessageRequest>
 */
function preSignupMailOf(ArrayObject $sent, string $templateKey): array
{
    return array_values(array_filter(
        $sent->getArrayCopy(),
        fn (SendMessageRequest $request): bool => $request->templateKey === $templateKey,
    ));
}

/**
 * @param  ArrayObject<int, SendMessageRequest>  $sent
 * @return list<string|null>
 */
function preSignupMailRecipients(ArrayObject $sent, string $templateKey): array
{
    return array_map(fn (SendMessageRequest $request): ?string => $request->recipientId, preSignupMailOf($sent, $templateKey));
}

function preSignupMailCompetition(string $eventId, int $teamSize, array $attributes = []): Competition
{
    return Competition::factory()->forEvent($eventId)->create([
        'slug' => 'main-cup',
        'discipline_id' => Discipline::factory()->teamSize($teamSize)->create()->getKey(),
        ...$attributes,
    ]);
}

it('tells a solo player their entry stands, on the entries topic, with a link to the tournament', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->id);
    $competition = preSignupMailCompetition($eventId, 1);

    $player = competitionEligibleUser($eventId, $brand->id);
    $team = app(CreateTeam::class)->handle($brand->id, $eventId, 'Solo Sam', $player);

    $sent = preSignupMailRecorder();

    app(EnterCompetition::class)->handle($competition, $team);

    $mails = preSignupMailOf($sent, 'competition.entry-confirmed');

    expect($mails)->toHaveCount(1)
        ->and($mails[0]->recipientId)->toBe($player)
        ->and($mails[0]->topicKey)->toBe('competition.entries')
        ->and($mails[0]->brandId)->toBe($brand->id)
        ->and($mails[0]->urgent)->toBeFalse();

    /** @var EntrantNoticeData $payload */
    $payload = $mails[0]->payload;

    expect($payload->competitionName)->toBe($competition->name)
        ->and($payload->teamName)->toBe('Solo Sam')
        ->and($payload->detail)->toBe('You are signed up for this tournament.')
        ->and($payload->url)->toEndWith('/events/event-'.strtolower($eventId).'/tournaments/main-cup');
});

it('tells every member of a team that entered with a full roster, and nobody about an entry still short', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->id);
    $competition = preSignupMailCompetition($eventId, 2);
    $other = preSignupMailCompetition($eventId, 3, ['slug' => 'side-cup']);

    $captain = competitionEligibleUser($eventId, $brand->id);
    $mate = competitionEligibleUser($eventId, $brand->id);
    $team = app(CreateTeam::class)->handle($brand->id, $eventId, 'Zwei', $captain);
    app(JoinTeamByCode::class)->handle($brand->id, (string) $team->refresh()->invite_code, $mate);

    $sent = preSignupMailRecorder();

    // Two of two: registered, and both are told.
    app(EnterCompetition::class)->handle($competition, $team->refresh());

    expect(preSignupMailRecipients($sent, 'competition.entry-confirmed'))->toBe([$captain, $mate])
        ->and(preSignupMailOf($sent, 'competition.entry-confirmed')[0]->payload->detail)->toBe('Your team is signed up for this tournament.');

    // Two of three: incomplete, so nothing is confirmed yet. Another team: this one now plays a
    // two-player contest and cannot enter a three-player one (D-CMP-61).
    $short = app(CreateTeam::class)->handle($brand->id, $eventId, 'Drei kurz', $captain);
    app(JoinTeamByCode::class)->handle($brand->id, (string) $short->refresh()->invite_code, $mate);
    $entrant = app(EnterCompetition::class)->handle($other, $short->refresh());

    expect($entrant->state)->toBe(EntrantState::Incomplete)
        ->and(preSignupMailOf($sent, 'competition.entry-confirmed'))->toHaveCount(2);
});

it('tells the whole team once when a short roster fills with the code, and says nothing when somebody leaves', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->id);
    $competition = preSignupMailCompetition($eventId, 3);

    $captain = competitionEligibleUser($eventId, $brand->id);
    $second = competitionEligibleUser($eventId, $brand->id);
    $third = competitionEligibleUser($eventId, $brand->id);

    $team = app(CreateTeam::class)->handle($brand->id, $eventId, 'Drei', $captain);
    $entrant = app(EnterCompetition::class)->handle($competition, $team);
    expect($entrant->state)->toBe(EntrantState::Incomplete);

    $sent = preSignupMailRecorder();

    // 2 of 3: still short, still silent.
    app(JoinTeamByCode::class)->handle($brand->id, (string) $team->refresh()->invite_code, $second);
    expect($sent->count())->toBe(0);

    // 3 of 3: complete. Everyone on the roster, the captain included, hears it.
    app(JoinTeamByCode::class)->handle($brand->id, (string) $team->refresh()->invite_code, $third);

    $mails = preSignupMailOf($sent, 'competition.roster-filled');

    expect($entrant->refresh()->state)->toBe(EntrantState::Registered)
        ->and(preSignupMailRecipients($sent, 'competition.roster-filled'))->toBe([$captain, $second, $third])
        ->and($mails[0]->topicKey)->toBe('competition.entries')
        ->and($mails[0]->payload->detail)->toBe('Your team is complete: every place on the roster is filled.')
        ->and($mails[0]->payload->teamName)->toBe('Drei');

    // A member leaves and the entry goes back to short: no mail for that.
    app(LeaveTeam::class)->handle($team->refresh(), $third);
    expect($entrant->refresh()->state)->toBe(EntrantState::Incomplete)
        ->and($sent->count())->toBe(3);
});

it('tells the team when the organizer completes it at the desk, and the picked person only once on a fill-up', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->id);
    $competition = preSignupMailCompetition($eventId, 2);
    $second = preSignupMailCompetition($eventId, 2, ['slug' => 'side-cup']);

    $captain = competitionEligibleUser($eventId, $brand->id);
    $helped = competitionEligibleUser($eventId, $brand->id);
    $filler = competitionEligibleUser($eventId, $brand->id);
    $otherCaptain = competitionEligibleUser($eventId, $brand->id);

    $deskTeam = app(CreateTeam::class)->handle($brand->id, $eventId, 'Am Tresen', $captain);
    app(EnterCompetition::class)->handle($competition, $deskTeam);
    $fillTeam = app(CreateTeam::class)->handle($brand->id, $eventId, 'Aus der Liste', $otherCaptain);
    $fillEntrant = app(EnterCompetition::class)->handle($second, $fillTeam);

    $sent = preSignupMailRecorder();

    app(AddTeamMember::class)->handle($deskTeam, $helped);

    expect(preSignupMailRecipients($sent, 'competition.roster-filled'))->toBe([$captain, $helped]);

    app(FillIncompleteEntrant::class)->handle($fillEntrant, [$filler]);

    // The fill-up has its own notice for the person it picked; the completion
    // notice does not say the same thing a second time.
    expect(preSignupMailRecipients($sent, 'competition.roster-filled'))->toBe([$captain, $helped, $filler]);
});

it('sends none of these mails for a brand that has the module off', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->id);
    $competition = preSignupMailCompetition($eventId, 2);

    $captain = competitionEligibleUser($eventId, $brand->id);
    $mate = competitionEligibleUser($eventId, $brand->id);
    $team = app(CreateTeam::class)->handle($brand->id, $eventId, 'Zwei', $captain);

    $sent = preSignupMailRecorder();

    // `competitionEligibleUser()` switched the module on so the tickets are
    // recorded; the brand turns it off again before anything is sent.
    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('competition'));

    app(JoinTeamByCode::class)->handle($brand->id, (string) $team->refresh()->invite_code, $mate);
    app(EnterCompetition::class)->handle($competition, $team->refresh());

    expect($sent->count())->toBe(0);
});

it('registers the four pre-signup templates in both languages, and the system withdrawal as transactional', function (): void {
    $registry = app(TemplateRegistry::class);

    foreach (['competition.entry-confirmed', 'competition.signup-closing-team', 'competition.signup-closing-interest', 'competition.entry-withdrawn-by-system'] as $key) {
        $template = $registry->get($key);

        expect($template->subjects)->toHaveKeys(['de', 'en'])
            ->and($template->bodies)->toHaveKeys(['de', 'en']);
    }

    // The topic map is the contract: the three bookkeeping mails are
    // `competition.entries`; the system's withdrawal is transactional
    // (D-CMP-43) and rides the non-suppressible `competition.ticket-lost`.
    $map = (new ReflectionClassConstant(EnterCompetition::class, 'TOPIC_BY_TEMPLATE'))->getValue();
    $urgent = (new ReflectionClassConstant(EnterCompetition::class, 'URGENT_TEMPLATES'))->getValue();

    expect($map['competition.entry-confirmed'])->toBe('competition.entries')
        ->and($map['competition.signup-closing-team'])->toBe('competition.entries')
        ->and($map['competition.signup-closing-interest'])->toBe('competition.entries')
        ->and($map['competition.entry-withdrawn-by-system'])->toBe('competition.ticket-lost')
        ->and($urgent)->toContain('competition.entry-withdrawn-by-system');
});

/*
 * ---------------------------------------------------------------------------
 * The reminder a day before signup closes
 * ---------------------------------------------------------------------------
 */

/**
 * A competition that closes in `$hours` hours, two to a team, at an event in
 * Berlin; returns it with the world the reminder reads.
 *
 * @return array{0: Competition, 1: string, 2: string, 3: string}
 */
function preSignupMailClosing(string $brandId, float $hours = 20, int $teamSize = 2): array
{
    $eventId = competitionPublicEvent($brandId);
    $competition = preSignupMailCompetition($eventId, $teamSize, [
        'signup_opens_at' => now()->subDays(5),
        'signup_closes_at' => now()->addMinutes((int) ($hours * 60)),
    ]);

    $captain = competitionEligibleUser($eventId, $brandId);
    $team = app(CreateTeam::class)->handle($brandId, $eventId, 'Fast voll', $captain);
    app(EnterCompetition::class)->handle($competition, $team);

    $interested = competitionEligibleUser($eventId, $brandId);
    app(ExpressInterest::class)->handle($competition, $interested, 'Suche Team');

    return [$competition, $eventId, $captain, $interested];
}

function preSignupMailRemind(Competition $competition): int
{
    return app(ActionDispatcher::class)->as(Actor::system('competition:signup-clock'))->dispatch(RemindSignupClosing::class, $competition, now());
}

it('reminds the captain of an incomplete team and the interested without a team, a day before the close', function (): void {
    $brand = $this->withBrand();
    [$competition, , $captain, $interested] = preSignupMailClosing($brand->id);

    // Somebody already playing for a team: their old interest row is ignored.
    $player = competitionEligibleUser($competition->event_id, $brand->id);
    (new CompetitionInterest(['competition_id' => $competition->id, 'user_id' => $player, 'note' => null]))
        ->forceFill(['brand_id' => $brand->id])->save();
    $team = Entrant::query()->where('competition_id', $competition->id)->firstOrFail()->team;
    (new CompetitionTeamMember(['competition_team_id' => $team->id, 'user_id' => $player, 'role' => 'member']))
        ->forceFill(['brand_id' => $brand->id])->save();

    $sent = preSignupMailRecorder();

    expect(preSignupMailRemind($competition))->toBe(2);

    $captainMail = preSignupMailOf($sent, 'competition.signup-closing-team');
    $interestedMail = preSignupMailOf($sent, 'competition.signup-closing-interest');

    expect($captainMail)->toHaveCount(1)
        ->and($captainMail[0]->recipientId)->toBe($captain)
        ->and($captainMail[0]->topicKey)->toBe('competition.entries')
        ->and($interestedMail)->toHaveCount(1)
        ->and($interestedMail[0]->recipientId)->toBe($interested)
        ->and($interestedMail[0]->topicKey)->toBe('competition.entries');

    /** @var SignupReminderData $payload */
    $payload = $captainMail[0]->payload;

    // The close, on the event's wall clock with its zone named (Berlin in November).
    expect($payload->teamName)->toBe('Fast voll')
        ->and($payload->missingPlayers)->toBe(1)
        ->and($payload->competitionName)->toBe($competition->name)
        ->and($payload->closesAt)->toMatch('/ CE(S)?T$/')
        ->and($payload->url)->toEndWith('/tournaments/main-cup')
        ->and($interestedMail[0]->payload->teamName)->toBeNull()
        ->and($interestedMail[0]->payload->closesAt)->toBe($payload->closesAt);
});

it('reminds once per competition, however often the sweep runs', function (): void {
    $brand = $this->withBrand();
    [$competition] = preSignupMailClosing($brand->id);

    $sent = preSignupMailRecorder();

    expect(preSignupMailRemind($competition))->toBe(2)
        ->and($competition->refresh()->signup_reminder_sent_at)->not->toBeNull();

    // Again, and from the scheduler's own command.
    expect(preSignupMailRemind($competition))->toBe(0);
    $this->artisan('competition:signup-tick')->assertSuccessful();

    expect($sent->count())->toBe(2);
});

it('reminds no competition that is not inside the day, already closed, not open yet or not published', function (): void {
    $brand = $this->withBrand();

    [$far] = preSignupMailClosing($brand->id, hours: 30);
    [$closed] = preSignupMailClosing($brand->id, hours: 20);
    $closed->forceFill(['signup_closes_at' => now()->subMinute()])->save();
    [$notOpen] = preSignupMailClosing($brand->id, hours: 20);
    $notOpen->forceFill(['signup_opens_at' => now()->addHour()])->save();
    [$signupClosed] = preSignupMailClosing($brand->id, hours: 20);
    $signupClosed->forceFill(['status' => CompetitionStatus::SignupClosed])->save();
    [$noClose] = preSignupMailClosing($brand->id, hours: 20);
    $noClose->forceFill(['signup_closes_at' => null])->save();

    $sent = preSignupMailRecorder();

    foreach ([$far, $closed, $notOpen, $signupClosed, $noClose] as $competition) {
        expect(preSignupMailRemind($competition->refresh()))->toBe(0);
    }

    $this->artisan('competition:signup-tick')->assertSuccessful();

    expect($sent->count())->toBe(0)
        ->and($far->refresh()->signup_reminder_sent_at)->toBeNull();

    // The edge: exactly 24 hours before the close is inside, a second more is not.
    // Noon of today, never a fixed date: the competitions above opened their
    // signup five days before the real now, so a fixed day that has slipped
    // into the past travels back to before the signup opened and the edge is
    // never inside (the test went red on 2026-11-03). Noon keeps clear of DST.
    $this->travelTo(CarbonImmutable::now()->setTime(12, 0));
    $far->forceFill(['signup_closes_at' => CarbonImmutable::now()->addHours(24)])->save();

    expect(RemindSignupClosing::isDue($far->refresh(), CarbonImmutable::now()))->toBeTrue();

    $far->forceFill(['signup_closes_at' => CarbonImmutable::now()->addHours(24)->addSecond()])->save();

    expect(RemindSignupClosing::isDue($far->refresh(), CarbonImmutable::now()))->toBeFalse();
});

it('sweeps from the tick for a brand with the module on and leaves one with it off alone', function (): void {
    $brand = $this->withBrand();
    [$competition] = preSignupMailClosing($brand->id);

    $sent = preSignupMailRecorder();

    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('competition'));
    $this->artisan('competition:signup-tick')->assertSuccessful();

    expect($sent->count())->toBe(0)
        ->and($competition->refresh()->signup_reminder_sent_at)->toBeNull();

    $this->activateModule('competition', $brand);
    $this->artisan('competition:signup-tick')->expectsOutputToContain('sent 2 signup reminder(s)')->assertSuccessful();

    expect($sent->count())->toBe(2)
        ->and($competition->refresh()->signup_reminder_sent_at)->not->toBeNull();
});

it('does not remind a team that is already complete', function (): void {
    $brand = $this->withBrand();
    [$competition, $eventId, $captain, $interested] = preSignupMailClosing($brand->id);
    $mate = competitionEligibleUser($eventId, $brand->id);
    $team = Entrant::query()->where('competition_id', $competition->id)->firstOrFail()->team;
    app(JoinTeamByCode::class)->handle($brand->id, (string) $team->invite_code, $mate);

    $sent = preSignupMailRecorder();

    expect(preSignupMailRemind($competition))->toBe(1)
        ->and(preSignupMailRecipients($sent, 'competition.signup-closing-team'))->toBe([])
        ->and(preSignupMailRecipients($sent, 'competition.signup-closing-interest'))->toBe([$interested])
        ->and($captain)->not->toBe($interested);
});
