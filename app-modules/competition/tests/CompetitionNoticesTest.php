<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Konventix\Competition\Actions\CheckInEntrant;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\DeclineIncompleteEntrant;
use Konventix\Competition\Actions\DisputeMatchResult;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\FillIncompleteEntrant;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Actions\ReportMatchResult;
use Konventix\Competition\Data\MatchReportData;
use Konventix\Competition\Enums\CheckInMode;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\ResultSubmissionMode;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Mail\TemplatedMail;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * The two §12 notices built in Task 8's fix round (design §14, "The two §12
 * notices"): `competition.match-disputed` to the other side of a dispute and
 * `competition.checked-in` to a checked-in roster. Each is sent once, to the
 * right people, after the commit, and never for a brand that has the module
 * off.
 *
 * Messaging's `SendMessage` is replaced by a recorder, so the test asserts who
 * was addressed with which template and nothing about delivery, which is
 * Messaging's business. `NotifiesRosterMembers` resolves it per recipient,
 * which is what makes the swap possible.
 *
 * Helper names prefixed: Pest helpers are process-global
 * (`.ai/rules/tests.md`).
 */

/**
 * Records every send request and returns the list by reference.
 *
 * @return ArrayObject<int, SendMessageRequest>
 */
function noticesTestRecorder(): ArrayObject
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
 * The recipients of one template, in send order.
 *
 * @param  ArrayObject<int, SendMessageRequest>  $sent
 * @return list<string|null>
 */
function noticesTestRecipients(ArrayObject $sent, string $templateKey): array
{
    return array_values(array_map(
        fn (SendMessageRequest $request): ?string => $request->recipientId,
        array_filter($sent->getArrayCopy(), fn (SendMessageRequest $request): bool => $request->templateKey === $templateKey),
    ));
}

/**
 * A two-entrant match whose sides may report.
 *
 * @return array{0: Competition, 1: CompetitionMatch, 2: array<int, string>, 3: array<string, string>}
 */
function noticesTestMatch(): array
{
    [$competition, , $members] = competitionFieldWithRosters(2, [
        'result_submission_mode' => ResultSubmissionMode::Participants,
    ]);

    $stage = competitionGeneratedStage($competition);
    $match = competitionMatchAt($stage, 1, 1);

    return [$competition, $match, competitionSidesOf($match), $members];
}

/**
 * Two entries of a two-a-side competition whose rosters hold only their
 * captain: incomplete, for the desk to fill or decline (§5.4). Returns the
 * two entrants, entrant ULID => its captain, and somebody eligible to fill a
 * roster with.
 *
 * @return array{0: Entrant, 1: Entrant, 2: array<string, string>, 3: string}
 */
function noticesTestIncompletePair(): array
{
    [$competition, [$short, $shorter], $members] = competitionFieldWithRosters(2, [
        'discipline_id' => Discipline::factory()->teamSize(2)->create()->getKey(),
    ]);

    foreach ([$short, $shorter] as $entrant) {
        $entrant->forceFill(['state' => EntrantState::Incomplete])->save();
    }

    $filler = competitionEligibleUser($competition->event_id, (string) $competition->brand_id);

    return [$short->refresh(), $shorter->refresh(), $members, $filler];
}

function noticesTestEntrant(string $entrantId): Entrant
{
    /** @var Entrant */
    return Entrant::query()->findOrFail($entrantId);
}

it('tells the other side once when its result is disputed', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [, $match, $sides, $members] = noticesTestMatch();

    $sent = noticesTestRecorder();

    app(ReportMatchResult::class)->handle($match, noticesTestEntrant($sides[1]), new MatchReportData(scores: [1 => 16, 2 => 9]), $members[$sides[1]]);
    app(DisputeMatchResult::class)->handle($match->fresh(), noticesTestEntrant($sides[2]), 'Das war 9:16.', $members[$sides[2]]);

    // Side 1 reported and is contested; side 2 raised the dispute and is told
    // nothing about its own act.
    expect(noticesTestRecipients($sent, 'competition.match-disputed'))->toBe([$members[$sides[1]]]);
});

it('tells the first reporter once when a counter-report turns into a dispute', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [, $match, $sides, $members] = noticesTestMatch();

    $sent = noticesTestRecorder();

    app(ReportMatchResult::class)->handle($match, noticesTestEntrant($sides[1]), new MatchReportData(scores: [1 => 16, 2 => 9]), $members[$sides[1]]);
    app(ReportMatchResult::class)->handle($match->fresh(), noticesTestEntrant($sides[2]), new MatchReportData(scores: [1 => 9, 2 => 16]), $members[$sides[2]]);

    expect($match->fresh()->isDisputed())->toBeTrue()
        ->and(noticesTestRecipients($sent, 'competition.match-disputed'))->toBe([$members[$sides[1]]])
        // The first report told side 2 once; the counter-report tells nobody
        // that a result was reported, it is a dispute.
        ->and(noticesTestRecipients($sent, 'competition.result-reported'))->toBe([$members[$sides[2]]]);
});

it('tells the whole roster once when the desk checks a team in, and nobody on a repeat click', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);

    $eventId = (string) Str::ulid();
    $competition = Competition::factory()->create([
        'event_id' => $eventId,
        'discipline_id' => Discipline::factory()->teamSize(2)->create()->getKey(),
        'check_in_mode' => CheckInMode::Desk,
    ]);

    $captain = competitionEligibleUser($eventId, (string) $brand->getKey());
    $mate = competitionEligibleUser($eventId, (string) $brand->getKey());
    $team = app(CreateTeam::class)->handle((string) $brand->getKey(), $eventId, 'Zwei', $captain);
    app(JoinTeamByCode::class)->handle((string) $brand->getKey(), $team->refresh()->invite_code, $mate);
    $entrant = app(EnterCompetition::class)->handle($competition, $team->refresh());

    $sent = noticesTestRecorder();

    app(CheckInEntrant::class)->handle($entrant);
    app(CheckInEntrant::class)->handle($entrant->refresh());

    expect(noticesTestRecipients($sent, 'competition.checked-in'))->toBe([$captain, $mate]);
});

it('leaves out the captain who checked the team in themselves', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);

    // The window is open: the competition starts in two hours and check-in
    // opens three hours before it (§6).
    $eventId = (string) Str::ulid();
    $competition = Competition::factory()->create([
        'event_id' => $eventId,
        'discipline_id' => Discipline::factory()->teamSize(2)->create()->getKey(),
        'check_in_mode' => CheckInMode::SelfService,
        'starts_at' => now()->addHours(2),
        'check_in_opens_minutes_before' => 180,
    ]);

    $captain = competitionEligibleUser($eventId, (string) $brand->getKey());
    $mate = competitionEligibleUser($eventId, (string) $brand->getKey());
    $team = app(CreateTeam::class)->handle((string) $brand->getKey(), $eventId, 'Zwei', $captain);
    app(JoinTeamByCode::class)->handle((string) $brand->getKey(), $team->refresh()->invite_code, $mate);
    $entrant = app(EnterCompetition::class)->handle($competition, $team->refresh());

    $sent = noticesTestRecorder();

    app(CheckInEntrant::class)->handle($entrant, $captain);

    expect(noticesTestRecipients($sent, 'competition.checked-in'))->toBe([$mate]);
});

it('tells the picked person of a fill-up and the roster of a decline, once each, after the commit', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [$short, $shorter, $members, $filler] = noticesTestIncompletePair();

    $sent = noticesTestRecorder();

    app(FillIncompleteEntrant::class)->handle($short, [$filler]);
    app(DeclineIncompleteEntrant::class)->handle($shorter);

    // The fill-up tells the person picked, not the captain who was already
    // there; the decline tells the roster it drops, which is its captain.
    expect(noticesTestRecipients($sent, 'competition.roster-filled'))->toBe([$filler])
        ->and(noticesTestRecipients($sent, 'competition.entry-declined'))->toBe([$members[$shorter->id]]);
});

it('sends no notice at all for a brand that has the module off', function (): void {
    $brand = $this->withBrand();
    [$competition, $match, $sides, $members] = noticesTestMatch();
    [$short, $shorter, , $filler] = noticesTestIncompletePair();

    // `competitionEligibleUser()` switched the module on so the filler holds a
    // ticket the presence projection could record; the brand turns it off
    // again before anything is sent.
    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('competition'));

    $sent = noticesTestRecorder();

    // The three older notices went out inline and ungated before the final
    // review's fix wave: the fill-up, the decline and the reported result.
    app(FillIncompleteEntrant::class)->handle($short, [$filler]);
    app(DeclineIncompleteEntrant::class)->handle($shorter);

    app(ReportMatchResult::class)->handle($match, noticesTestEntrant($sides[1]), new MatchReportData(scores: [1 => 16, 2 => 9]), $members[$sides[1]]);
    app(DisputeMatchResult::class)->handle($match->fresh(), noticesTestEntrant($sides[2]), 'Das war 9:16.', $members[$sides[2]]);

    // The field builder's entrants are registered, so the desk can check one in.
    app(CheckInEntrant::class)->handle(noticesTestEntrant($sides[1]));

    expect($match->fresh()->isDisputed())->toBeTrue()
        ->and(noticesTestEntrant($sides[1])->checked_in_at)->not->toBeNull()
        ->and(noticesTestRecipients($sent, 'competition.match-disputed'))->toBe([])
        ->and(noticesTestRecipients($sent, 'competition.checked-in'))->toBe([])
        ->and($short->refresh()->state)->toBe(EntrantState::Registered)
        ->and($shorter->refresh()->state)->toBe(EntrantState::Withdrawn)
        ->and($sent->count())->toBe(0);

    expect($competition->exists)->toBeTrue();
});

it('tells a German recipient about a reported result in German when the reporter\'s request ran in English', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    [, $match, $sides, $members] = noticesTestMatch();

    // C2: `noticesTestMatch()`'s roster members are bare ULIDs with no
    // `users` row. `SendMessage` resolves the locale through
    // `LocaleResolver::forUserId()`, which reads Identity's `users.locale`
    // column — never the `Recipient` projection `UserProfileUpdated` feeds
    // below — so the recipient needs an actual account here.
    User::factory()->create(['id' => $members[$sides[2]], 'locale' => 'de']);

    // The recipient's own account locale, projected into Messaging's
    // recipient read model exactly the way a real account does (#338: this
    // is the locale `SendMessage`/`TemplateRenderer` must render in, never
    // the acting request's).
    event(new UserProfileUpdated(
        userId: $members[$sides[2]],
        email: 'opponent@example.test',
        displayName: 'Opponent',
        username: 'opponent',
        tagline: null,
        statusEmoji: null,
        socialLinks: [],
        visibility: 'internal',
        listedInAttendees: true,
        locale: 'de',
        updatedAt: now()->toIso8601String(),
    ));

    // The reporter's own request ran in English — the acting locale, not the
    // recipient's, and the bug this test guards against is the two getting
    // conflated.
    app()->setLocale('en');
    Mail::fake();

    app(ReportMatchResult::class)->handle($match, noticesTestEntrant($sides[1]), new MatchReportData(scores: [1 => 16, 2 => 9]), $members[$sides[1]]);

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail): bool {
        $html = $mail->render();

        expect($html)
            ->toContain('Das gegnerische Team hat ein Ergebnis gemeldet. Bestätige es oder melde dein eigenes.')
            ->not->toContain('The opposing team reported a result. Confirm it or report your own.');

        return true;
    });
});
