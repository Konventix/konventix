<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Actions\AddEntrant;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\DisqualifyEntrant;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Actions\WithdrawEntrant;
use Konventix\Competition\Blocks\CompetitionParticipantsBlock;
use Konventix\Competition\Data\EntrantNoticeData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\WithdrawalReason;
use Konventix\Competition\Events\EntrantRegistered;
use Konventix\Competition\Exceptions\CompetitionEntryException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EntryTicket;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * "Add an entry" (#680): an organizer enters a person, solo or as the captain
 * of a new team, under `competition.manage-entrants`.
 *
 * Every refusal is asked beside a success of the same setup, and each one
 * compares a snapshot of everything the Action could have written or sent —
 * entries, teams, players, ticket locks, audit rows, mails — so "refused"
 * means "nothing happened", not only "an error showed".
 *
 * Helper names prefixed: Pest helpers are process-global (`.ai/rules/tests.md`).
 */
function addEntrantUrl(Competition|string $competition): string
{
    $id = $competition instanceof Competition ? $competition->getKey() : $competition;

    return 'http://admin.tournaments.test/admin/competitions/'.$id.'/entrants';
}

/** A competition of the brand with its own public event and a discipline of `$teamSize`. */
function addEntrantCompetition(Brand $brand, int $teamSize = 1, array $attributes = []): Competition
{
    $eventId = competitionListedEvent($brand->id);

    return Competition::factory()->forEvent($eventId)->create([
        'slug' => 'main-cup',
        'discipline_id' => Discipline::factory()->teamSize($teamSize)->create()->getKey(),
        ...$attributes,
    ]);
}

/** A person holding a ticket in their own name for the event, with a handle. */
function addEntrantPlayer(Competition $competition, string $handle): string
{
    $userId = competitionEligibleUser($competition->event_id, $competition->brand_id);
    competitionParticipantName($userId, 'Real '.ucfirst($handle), $handle);

    return $userId;
}

/** @return array{0: Operator, 1: User} */
function addEntrantOperator(bool $manage = true): array
{
    return competitionOperator([
        'platform.access-admin',
        'competition.view-competitions',
        ...($manage ? ['competition.manage-entrants'] : []),
    ]);
}

/**
 * Everything the Action could have written or sent.
 *
 * @param  ArrayObject<int, SendMessageRequest>  $sent
 * @return array<string, int>
 */
function addEntrantSnapshot(ArrayObject $sent): array
{
    return [
        'entrants' => Entrant::withoutBrandScope()->count(),
        'teams' => CompetitionTeam::withoutBrandScope()->count(),
        'players' => CompetitionTeamMember::withoutBrandScope()->count(),
        'locks' => count(competitionLocks()),
        'entryTickets' => EntryTicket::withoutBrandScope()->count(),
        'audit' => DB::table('audit_log_entries')->where('action', 'competition.entry-created')->count(),
        'mails' => $sent->count(),
    ];
}

/**
 * The notices of one template, in send order.
 *
 * @param  ArrayObject<int, SendMessageRequest>  $sent
 * @return list<SendMessageRequest>
 */
function addEntrantMailsOf(ArrayObject $sent, string $template = 'competition.entry-confirmed'): array
{
    return array_values(array_filter($sent->getArrayCopy(), fn (SendMessageRequest $request): bool => $request->templateKey === $template));
}

it('enters a person in a solo tournament as a team of one, who holds their ticket, is listed and is told once', function (): void {
    $brand = $this->withBrand();
    $competition = addEntrantCompetition($brand, 1);
    $player = addEntrantPlayer($competition, 'tina');
    [, $admin] = addEntrantOperator();
    $sent = competitionApiMessageRecorder();

    $this->actingAs($admin)->post(addEntrantUrl($competition), ['userId' => $player])->assertSessionHasNoErrors();

    $entrant = Entrant::withoutBrandScope()->where('competition_id', $competition->id)->sole();
    $team = CompetitionTeam::withoutBrandScope()->findOrFail($entrant->competition_team_id);

    // A team of one, the person its captain, named after their handle (never the real name).
    expect($entrant->state)->toBe(EntrantState::Registered)
        ->and($team->name)->toBe('tina')
        ->and($team->memberUserIds())->toBe([$player])
        ->and($team->captain()?->user_id)->toBe($player);

    // The ticket rests on the entry.
    expect(competitionLocks())->toHaveCount(1)
        ->and(competitionLocks()[0]['entrant'])->toBe($entrant->id);

    // The public participant list names the entry, by handle.
    $this->withBrand($brand);
    $this->activateModule('competition', $brand);
    $props = (new CompetitionParticipantsBlock)->resolve(['competitionId' => $competition->id, 'heading' => null, 'showMembers' => true]);
    expect($props['teams'])->toBe([['name' => 'tina', 'incomplete' => false, 'members' => [['username' => 'tina', 'profileUrl' => null]]]]);

    // One notice, to the person, on the entries topic, with the way back to the tournament.
    $mails = addEntrantMailsOf($sent);
    expect($sent)->toHaveCount(1)
        ->and($mails)->toHaveCount(1)
        ->and($mails[0]->recipientId)->toBe($player)
        ->and($mails[0]->topicKey)->toBe('competition.entries')
        ->and($mails[0]->brandId)->toBe($brand->id);

    /** @var EntrantNoticeData $payload */
    $payload = $mails[0]->payload;
    expect($payload->detail)->toBe('The organizers signed you up for this tournament.')
        ->and($payload->teamName)->toBe('tina')
        ->and($payload->url)->toEndWith('/tournaments/main-cup');
});

it('enters a person in a team tournament as captain of a new team the organizer names, incomplete until it fills', function (): void {
    $brand = $this->withBrand();
    $competition = addEntrantCompetition($brand, 3);
    $captain = addEntrantPlayer($competition, 'cora');
    $mate = addEntrantPlayer($competition, 'max');
    [, $admin] = addEntrantOperator();
    $sent = competitionApiMessageRecorder();

    $this->actingAs($admin)->post(addEntrantUrl($competition), ['userId' => $captain, 'name' => 'Die Kellerkinder'])->assertSessionHasNoErrors();

    $entrant = Entrant::withoutBrandScope()->where('competition_id', $competition->id)->sole();
    $team = CompetitionTeam::withoutBrandScope()->findOrFail($entrant->competition_team_id);

    expect($entrant->state)->toBe(EntrantState::Incomplete)
        ->and($team->name)->toBe('Die Kellerkinder')
        ->and($team->captain()?->user_id)->toBe($captain)
        ->and($team->invite_code)->not->toBe('')
        ->and(competitionLocks())->toHaveCount(1);

    $mails = addEntrantMailsOf($sent);
    expect($mails)->toHaveCount(1)
        ->and($mails[0]->recipientId)->toBe($captain);

    /** @var EntrantNoticeData $payload */
    $payload = $mails[0]->payload;
    expect($payload->detail)->toContain('captain of a new team')
        ->and($payload->teamName)->toBe('Die Kellerkinder');

    // The team grows as any other does: the invite code, and the desk's "Add a player".
    app(JoinTeamByCode::class)->handle($brand->id, $team->invite_code, $mate);
    expect($entrant->refresh()->state)->toBe(EntrantState::Incomplete)
        ->and(competitionLocks())->toHaveCount(2);
});

it('answers a taken team name as a field error and a missing one in a team tournament, writing nothing', function (): void {
    $brand = $this->withBrand();
    $competition = addEntrantCompetition($brand, 3);
    $first = addEntrantPlayer($competition, 'cora');
    $second = addEntrantPlayer($competition, 'max');
    [, $admin] = addEntrantOperator();

    $this->actingAs($admin)->post(addEntrantUrl($competition), ['userId' => $first, 'name' => 'Kellerkinder'])->assertSessionHasNoErrors();

    $sent = competitionApiMessageRecorder();
    $before = addEntrantSnapshot($sent);

    $this->actingAs($admin)->post(addEntrantUrl($competition), ['userId' => $second, 'name' => 'Kellerkinder'])->assertSessionHasErrors('name');
    $this->actingAs($admin)->post(addEntrantUrl($competition), ['userId' => $second])->assertSessionHasErrors('name');
    $this->actingAs($admin)->post(addEntrantUrl($competition), ['userId' => $second, 'name' => '   '])->assertSessionHasErrors('name');

    expect(addEntrantSnapshot($sent))->toBe($before);
});

it('refuses with a reason and writes and sends nothing', function (Closure $arrange, string $reason): void {
    $brand = $this->withBrand();
    [$competition, $player] = $arrange($brand);
    [, $admin] = addEntrantOperator();
    $sent = competitionApiMessageRecorder();
    $before = addEntrantSnapshot($sent);

    $response = $this->actingAs($admin)->post(addEntrantUrl($competition), ['userId' => $player, 'name' => 'Newcomers']);

    $response->assertSessionHasErrors('entrant');
    expect(session('errors')->get('entrant')[0])->toContain($reason)
        ->and(addEntrantSnapshot($sent))->toBe($before);
})->with([
    'no ticket in their own name' => [
        function (Brand $brand): array {
            $competition = addEntrantCompetition($brand, 1);

            return [$competition, (string) Str::ulid()];
        },
        'no ticket in their own name',
    ],
    'a ticket that was revoked' => [
        function (Brand $brand): array {
            $competition = addEntrantCompetition($brand, 1);
            $player = (string) Str::ulid();
            competitionRevokeTicket(competitionTicket($competition->event_id, $brand->id, $player));

            return [$competition, $player];
        },
        'no ticket in their own name',
    ],
    'a live entry of their own' => [
        function (Brand $brand): array {
            $competition = addEntrantCompetition($brand, 1);
            $player = addEntrantPlayer($competition, 'tina');
            $team = app(CreateTeam::class)->handle($brand->id, $competition->event_id, 'Tinas Team', $player);
            app(EnterCompetition::class)->handle($competition, $team);

            return [$competition, $player];
        },
        'already plays for another team in this competition',
    ],
    'a drawn bracket' => [
        function (Brand $brand): array {
            [$competition] = competitionFieldWithRosters(4, [
                'status' => CompetitionStatus::SignupClosed,
                'discipline_id' => Discipline::factory()->teamSize(1)->create()->getKey(),
            ]);
            competitionPublicEvent($brand->id, $competition->event_id);
            competitionGeneratedStage($competition);
            $player = addEntrantPlayer($competition, 'tina');

            return [$competition, $player];
        },
        'bracket is already drawn',
    ],
    'a draft' => [
        function (Brand $brand): array {
            $competition = addEntrantCompetition($brand, 1, ['status' => CompetitionStatus::Draft, 'published_at' => null]);

            return [$competition, addEntrantPlayer($competition, 'tina')];
        },
        'this one is draft',
    ],
    'a cancelled competition' => [
        function (Brand $brand): array {
            $competition = addEntrantCompetition($brand, 1, ['status' => CompetitionStatus::Cancelled]);

            return [$competition, addEntrantPlayer($competition, 'tina')];
        },
        'this one is cancelled',
    ],
    'a running competition' => [
        function (Brand $brand): array {
            $competition = addEntrantCompetition($brand, 1, ['status' => CompetitionStatus::Running]);

            return [$competition, addEntrantPlayer($competition, 'tina')];
        },
        'this one is running',
    ],
    'a finished competition' => [
        function (Brand $brand): array {
            $competition = addEntrantCompetition($brand, 1, ['status' => CompetitionStatus::Finished]);

            return [$competition, addEntrantPlayer($competition, 'tina')];
        },
        'this one is finished',
    ],
    'a full field' => [
        function (Brand $brand): array {
            $competition = addEntrantCompetition($brand, 1, ['max_entrants' => 1]);
            Entrant::factory()->create(['competition_id' => $competition->id]);

            return [$competition, addEntrantPlayer($competition, 'tina')];
        },
        'The competition is full',
    ],
]);

it('treats a full field exactly as self-service does: refused, an incomplete team included, no waiting list', function (): void {
    $brand = $this->withBrand();
    $competition = addEntrantCompetition($brand, 2, ['max_entrants' => 1]);
    $holder = addEntrantPlayer($competition, 'holder');
    $holdersTeam = app(CreateTeam::class)->handle($brand->id, $competition->event_id, 'Holders', $holder);
    app(EnterCompetition::class)->handle($competition, $holdersTeam);
    expect(Entrant::withoutBrandScope()->where('competition_id', $competition->id)->sole()->state)->toBe(EntrantState::Incomplete);

    $late = addEntrantPlayer($competition, 'late');
    $team = app(CreateTeam::class)->handle($brand->id, $competition->event_id, 'Late Team', $late);

    // Self-service and the desk give the same refusal for the same full field…
    expect(fn () => app(EnterCompetition::class)->handle($competition, $team))->toThrow(CompetitionEntryException::class, 'already holds its limit');
    expect(fn () => app(AddEntrant::class)->handle($competition, addEntrantPlayer($competition, 'later'), 'Later Team'))
        ->toThrow(CompetitionEntryException::class, 'already holds its limit');

    // …and raising the limit is what lets the desk add one more.
    $competition->forceFill(['max_entrants' => 2])->save();
    expect(app(AddEntrant::class)->handle($competition, addEntrantPlayer($competition, 'third'), 'Third Team'))->toBeInstanceOf(Entrant::class);
});

it('adds after signup has closed, by state or by window, where self-service stays refused', function (Closure $close): void {
    $brand = $this->withBrand();
    $competition = addEntrantCompetition($brand, 1);
    $close($competition);
    $selfService = addEntrantPlayer($competition, 'selfie');
    $player = addEntrantPlayer($competition, 'tina');
    [, $admin] = addEntrantOperator();

    $team = app(CreateTeam::class)->handle($brand->id, $competition->event_id, 'Selfies', $selfService);
    expect(fn () => app(EnterCompetition::class)->handle($competition->refresh(), $team))
        ->toThrow(CompetitionEntryException::class, 'is not open');

    $this->actingAs($admin)->post(addEntrantUrl($competition), ['userId' => $player])->assertSessionHasNoErrors();

    $entrant = Entrant::withoutBrandScope()->where('competition_id', $competition->id)->sole();
    expect($entrant->state)->toBe(EntrantState::Registered)
        ->and(CompetitionTeam::withoutBrandScope()->findOrFail($entrant->competition_team_id)->memberUserIds())->toBe([$player]);
})->with([
    'the organizer closed it' => [fn (Competition $competition) => $competition->forceFill(['status' => CompetitionStatus::SignupClosed])->save()],
    'its window ran out' => [fn (Competition $competition) => $competition->forceFill(['signup_closes_at' => now()->subHour()])->save()],
    'its window has not opened' => [fn (Competition $competition) => $competition->forceFill(['signup_opens_at' => now()->addDay()])->save()],
]);

it('is refused without manage-entrants, shows no control and writes nothing', function (): void {
    $brand = $this->withBrand();
    $competition = addEntrantCompetition($brand, 1);
    $player = addEntrantPlayer($competition, 'tina');
    [, $viewer] = addEntrantOperator(manage: false);
    $sent = competitionApiMessageRecorder();
    $before = addEntrantSnapshot($sent);

    $this->actingAs($viewer)->post(addEntrantUrl($competition), ['userId' => $player])->assertForbidden();

    expect(addEntrantSnapshot($sent))->toBe($before);

    // The page carries no right to manage, hence the control the page shows only for it is absent.
    $this->actingAs($viewer)->get(addEntrantUrl($competition))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canManage', false));

    [, $manager] = addEntrantOperator();
    $this->actingAs($manager)->get(addEntrantUrl($competition))
        ->assertInertia(fn (AssertableInertia $page) => $page->where('canManage', true)->where('competition.status', 'published'));
});

it('does not reach another brand\'s competition, nor a person with a ticket only for another brand', function (): void {
    $brand = $this->withBrand();
    $competition = addEntrantCompetition($brand, 1);

    $other = Brand::factory()->for(Operator::factory()->create())->create();
    $this->withBrand($other);
    $foreign = addEntrantCompetition($other, 1);
    $foreignPlayer = addEntrantPlayer($foreign, 'ferdi');
    $this->withBrand($brand);

    [, $admin] = addEntrantOperator();
    $sent = competitionApiMessageRecorder();
    $before = addEntrantSnapshot($sent);

    // The other operator's competition is not there for this console.
    $this->actingAs($admin)->post(addEntrantUrl($foreign), ['userId' => $foreignPlayer])->assertNotFound();

    // A person who holds a ticket for a foreign event holds none for this one.
    $this->actingAs($admin)->post(addEntrantUrl($competition), ['userId' => $foreignPlayer, 'name' => 'Visitors'])
        ->assertSessionHasErrors('entrant');

    expect(addEntrantSnapshot($sent))->toBe($before);
});

it('audits the entry as the organizer who made it, with the entrant as subject and no names in the context', function (): void {
    $brand = $this->withBrand();
    $competition = addEntrantCompetition($brand, 3);
    $player = addEntrantPlayer($competition, 'cora');
    [, $admin] = addEntrantOperator();
    competitionApiMessageRecorder();

    $this->actingAs($admin)->post(addEntrantUrl($competition), ['userId' => $player, 'name' => 'Die Kellerkinder'])->assertSessionHasNoErrors();

    $entrant = Entrant::withoutBrandScope()->where('competition_id', $competition->id)->sole();
    $rows = DB::table('audit_log_entries')->where('action', 'competition.entry-created')->get();

    expect($rows)->toHaveCount(1);

    $row = $rows->first();
    $context = json_decode((string) $row->context, true);

    expect($row->actor_type)->toBe('user')
        ->and($row->actor_id)->toBe((string) $admin->getKey())
        ->and($row->subject_id)->toBe($entrant->id)
        ->and($row->brand_id)->toBe($brand->id)
        ->and($context)->toBe([
            'competition_id' => $competition->id,
            'competition_team_id' => $entrant->competition_team_id,
            'user_id' => $player,
            'state' => 'incomplete',
        ])
        ->and(json_encode($context))->not->toContain('Kellerkinder')
        ->and(json_encode($context))->not->toContain('cora');
});

it('announces the entry as self-service does, once, after the commit', function (): void {
    $brand = $this->withBrand();
    $competition = addEntrantCompetition($brand, 1);
    $player = addEntrantPlayer($competition, 'tina');
    Event::fake([EntrantRegistered::class]);
    competitionApiMessageRecorder();

    $entrant = app(AddEntrant::class)->handle($competition, $player);

    Event::assertDispatchedTimes(EntrantRegistered::class, 1);
    Event::assertDispatched(EntrantRegistered::class, fn (EntrantRegistered $event): bool => $event->entrantId === $entrant->id
        && $event->competitionId === $competition->id
        && $event->memberUserIds === [$player]
        && $event->state === 'registered'
        && $event->teamName === 'tina'
        && $event->brandId === $brand->id);
});

it('announces and tells nothing when the entry is refused after the team was made', function (): void {
    $brand = $this->withBrand();
    $competition = addEntrantCompetition($brand, 1);
    $player = addEntrantPlayer($competition, 'tina');
    $other = app(CreateTeam::class)->handle($brand->id, $competition->event_id, 'Tinas Team', $player);
    app(EnterCompetition::class)->handle($competition, $other);

    Event::fake([EntrantRegistered::class]);
    $sent = competitionApiMessageRecorder();
    $before = addEntrantSnapshot($sent);

    // The team and the player are written first, the live entry refuses last (D-CMP-48): all rolled back.
    expect(fn () => app(AddEntrant::class)->handle($competition, $player, 'Again'))->toThrow(CompetitionEntryException::class);

    Event::assertNotDispatched(EntrantRegistered::class);
    expect(addEntrantSnapshot($sent))->toBe($before);
});

it('lets the organizer withdraw the entry, and a lost ticket take the person out, like any other', function (): void {
    $brand = $this->withBrand();
    $competition = addEntrantCompetition($brand, 1);
    $withdrawn = addEntrantPlayer($competition, 'wanda');
    $lostTicket = (string) Str::ulid();
    $admission = competitionTicket($competition->event_id, $brand->id, $lostTicket);
    competitionParticipantName($lostTicket, 'Real Lost', 'lost');
    competitionApiMessageRecorder();

    $first = app(AddEntrant::class)->handle($competition, $withdrawn);
    $second = app(AddEntrant::class)->handle($competition, $lostTicket);
    expect(competitionLocks())->toHaveCount(2);

    app(WithdrawEntrant::class)->handle($first, WithdrawalReason::OrganizerWithdrew);
    expect($first->refresh()->state)->toBe(EntrantState::Withdrawn)
        ->and(competitionLocks())->toHaveCount(1);

    // The person may be entered again once the old entry left the field (D-CMP-48).
    $again = app(AddEntrant::class)->handle($competition, $withdrawn, 'wanda-again');
    expect($again->state)->toBe(EntrantState::Registered)
        ->and(competitionLocks())->toHaveCount(2);

    competitionRevokeTicket($admission);
    expect($second->refresh()->state)->toBe(EntrantState::Withdrawn)
        ->and($second->withdrawal_reason)->toBe(WithdrawalReason::TicketLost)
        ->and(competitionLocks())->toHaveCount(1);

    app(DisqualifyEntrant::class)->handle($again);
    expect(competitionLocks())->toBe([]);
});

it('does not tell the person a second time when the sweep runs, and the sweep leaves the entry alone', function (): void {
    $brand = $this->withBrand();
    $competition = addEntrantCompetition($brand, 1);
    $player = addEntrantPlayer($competition, 'tina');
    $sent = competitionApiMessageRecorder();

    app(AddEntrant::class)->handle($competition, $player);
    expect($sent)->toHaveCount(1);

    $this->artisan('competition:signup-tick')->assertSuccessful();

    expect($sent)->toHaveCount(1)
        ->and(Entrant::withoutBrandScope()->where('competition_id', $competition->id)->sole()->state)->toBe(EntrantState::Registered);
});

it('refuses the Action to a person without the capability, audited, and writes nothing', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $competition = addEntrantCompetition($brand, 1);
    $player = addEntrantPlayer($competition, 'tina');

    competitionAssertDenied(AddEntrant::class, $competition, $player);

    expect(Entrant::withoutBrandScope()->count())->toBe(0);
});
