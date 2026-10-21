<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Events\AdmissionUnlocked;
use Konventix\Admission\Models\Admission;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\EnterCompetition;
use Konventix\Competition\Actions\FinishCompetition;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Actions\RemoveLostTicketHolder;
use Konventix\Competition\Actions\UpdateCompetition;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Data\EntrantNoticeData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\EntrantState;
use Konventix\Competition\Enums\WithdrawalReason;
use Konventix\Competition\Events\EntrantWithdrawn;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\EntryTicket;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * A player whose locked ticket stops holding leaves the entry (D-CMP-39,
 * amending D-CMP-05; ADR-0085): a solo entry is withdrawn with
 * `ticket_lost`, in a team only the member goes and the team keeps its slot
 * as `incomplete`, and a person who still holds another valid ticket stays,
 * on that one. The revocations here are Admission's own — a cancelled
 * registration — so the unlock arrives exactly as in production; the
 * listener is queued, and the test queue is sync.
 *
 * Messaging's `SendMessage` is replaced by a recorder (`PreSignupMailsTest`'s
 * shape). Helper names prefixed `lostTicket*` (`.ai/rules/tests.md`).
 */

/**
 * @return ArrayObject<int, SendMessageRequest>
 */
function lostTicketMailRecorder(): ArrayObject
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
 * The system's withdrawal mails, as [recipient, detail] in send order.
 *
 * @param  ArrayObject<int, SendMessageRequest>  $sent
 * @return list<array{0: string|null, 1: string}>
 */
function lostTicketMails(ArrayObject $sent): array
{
    return array_values(array_map(
        fn (SendMessageRequest $request): array => [$request->recipientId, $request->payload instanceof EntrantNoticeData ? $request->payload->detail : ''],
        array_filter($sent->getArrayCopy(), fn (SendMessageRequest $request): bool => $request->templateKey === 'competition.entry-withdrawn-by-system'),
    ));
}

function lostTicketCompetition(string $eventId, int $teamSize, string $slug = 'main-cup'): Competition
{
    return Competition::factory()->forEvent($eventId)->create([
        'name' => 'Main Cup',
        'slug' => $slug,
        'discipline_id' => Discipline::factory()->teamSize($teamSize)->create()->getKey(),
    ]);
}

/**
 * @param  list<string>  $members
 */
function lostTicketTeam(string $brandId, string $eventId, string $name, string $captain, array $members = []): CompetitionTeam
{
    $team = app(CreateTeam::class)->handle($brandId, $eventId, $name, $captain);

    foreach ($members as $member) {
        app(JoinTeamByCode::class)->handle($brandId, (string) $team->refresh()->invite_code, $member);
    }

    return $team->refresh();
}

it('withdraws a solo entry whose ticket was refunded, tells the player once, and frees the slot', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->id);
    $competition = lostTicketCompetition($eventId, 1);

    $player = (string) Str::ulid();
    $ticket = competitionTicket($eventId, $brand->id, $player);
    $entrant = app(EnterCompetition::class)->handle($competition, lostTicketTeam($brand->id, $eventId, 'Solo Sam', $player));

    $sent = lostTicketMailRecorder();
    Event::fake([EntrantWithdrawn::class]);

    competitionRevokeTicket($ticket);

    expect($entrant->refresh()->state)->toBe(EntrantState::Withdrawn)
        ->and($entrant->withdrawal_reason)->toBe(WithdrawalReason::TicketLost)
        ->and(Entrant::countSlotHolders($brand->id, $competition->id))->toBe(0)
        ->and(EntryTicket::withoutBrandScope()->where('entrant_id', $entrant->id)->exists())->toBeFalse()
        ->and(competitionLocks())->toBe([])
        ->and(lostTicketMails($sent))->toBe([[$player, RemoveLostTicketHolder::LEFT_DETAIL]]);

    $mail = array_values(array_filter($sent->getArrayCopy(), fn (SendMessageRequest $r): bool => $r->templateKey === 'competition.entry-withdrawn-by-system'))[0];

    expect($mail->topicKey)->toBe('competition.ticket-lost')
        ->and($mail->urgent)->toBeTrue()
        ->and($mail->payload->competitionName)->toBe('Main Cup')
        ->and($mail->payload->teamName)->toBe('Solo Sam')
        ->and($mail->payload->url)->toEndWith('/tournaments/main-cup');

    Event::assertDispatched(EntrantWithdrawn::class, fn (EntrantWithdrawn $e): bool => $e->entrantId === $entrant->id
        && $e->reason === 'ticket_lost'
        && $e->finalState === 'withdrawn');
});

it('takes only the member off a team whose ticket went, keeps the slot as incomplete, and tells the member and the captain', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->id);
    $competition = lostTicketCompetition($eventId, 3);

    $captain = (string) Str::ulid();
    $second = (string) Str::ulid();
    $third = (string) Str::ulid();
    $captainTicket = competitionTicket($eventId, $brand->id, $captain);
    $secondTicket = competitionTicket($eventId, $brand->id, $second);
    $thirdTicket = competitionTicket($eventId, $brand->id, $third);

    $team = lostTicketTeam($brand->id, $eventId, 'Drei', $captain, [$second, $third]);
    $entrant = app(EnterCompetition::class)->handle($competition, $team);
    expect($entrant->state)->toBe(EntrantState::Registered);

    $sent = lostTicketMailRecorder();

    competitionRevokeTicket($secondTicket);

    expect($team->refresh()->memberUserIds())->toBe([$captain, $third])
        ->and($entrant->refresh()->state)->toBe(EntrantState::Incomplete)
        ->and($entrant->withdrawal_reason)->toBeNull()
        ->and(Entrant::countSlotHolders($brand->id, $competition->id))->toBe(1)
        ->and(competitionLocks())->toEqualCanonicalizing([
            ['admission' => $captainTicket->id, 'entrant' => $entrant->id],
            ['admission' => $thirdTicket->id, 'entrant' => $entrant->id],
        ])
        ->and(lostTicketMails($sent))->toBe([
            [$second, RemoveLostTicketHolder::LEFT_DETAIL],
            [$captain, RemoveLostTicketHolder::CAPTAIN_DETAIL],
        ]);
});

it('hands the captaincy on when the captain\'s ticket goes, and tells the new captain', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->id);
    $competition = lostTicketCompetition($eventId, 2);

    $captain = (string) Str::ulid();
    $mate = (string) Str::ulid();
    $captainTicket = competitionTicket($eventId, $brand->id, $captain);
    competitionTicket($eventId, $brand->id, $mate);

    $team = lostTicketTeam($brand->id, $eventId, 'Zwei', $captain, [$mate]);
    $entrant = app(EnterCompetition::class)->handle($competition, $team);

    $sent = lostTicketMailRecorder();

    competitionRevokeTicket($captainTicket);

    expect($team->refresh()->memberUserIds())->toBe([$mate])
        ->and($team->captain()?->user_id)->toBe($mate)
        ->and($entrant->refresh()->state)->toBe(EntrantState::Incomplete)
        ->and(lostTicketMails($sent))->toBe([
            [$captain, RemoveLostTicketHolder::LEFT_DETAIL],
            [$mate, RemoveLostTicketHolder::CAPTAIN_DETAIL],
        ]);
});

it('takes the member out of every entry of the team at the event, one mail per entry', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->id);
    $main = lostTicketCompetition($eventId, 2, 'main-cup');
    $side = lostTicketCompetition($eventId, 2, 'side-cup');

    $captain = (string) Str::ulid();
    $mate = (string) Str::ulid();
    competitionTicket($eventId, $brand->id, $captain);
    $mateTicket = competitionTicket($eventId, $brand->id, $mate);

    $team = lostTicketTeam($brand->id, $eventId, 'Zwei', $captain, [$mate]);
    $mainEntry = app(EnterCompetition::class)->handle($main, $team);
    $sideEntry = app(EnterCompetition::class)->handle($side, $team->refresh());

    $sent = lostTicketMailRecorder();

    // One revocation, two locks: two unlocks reach the listener. The first
    // takes the member off the team, the second finds nothing left to do.
    competitionRevokeTicket($mateTicket);

    expect($team->refresh()->memberUserIds())->toBe([$captain])
        ->and($mainEntry->refresh()->state)->toBe(EntrantState::Incomplete)
        ->and($sideEntry->refresh()->state)->toBe(EntrantState::Incomplete)
        ->and(lostTicketMails($sent))->toHaveCount(4)
        ->and(array_column(lostTicketMails($sent), 0))->toBe([$mate, $captain, $mate, $captain]);
});

it('locks the person\'s other valid ticket instead, and takes nobody out', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->id);
    $competition = lostTicketCompetition($eventId, 1);

    $player = (string) Str::ulid();
    $first = competitionTicket($eventId, $brand->id, $player);
    $second = competitionTicket($eventId, $brand->id, $player);
    $entrant = app(EnterCompetition::class)->handle($competition, lostTicketTeam($brand->id, $eventId, 'Zwei Tickets', $player));

    // ADR-0085 point 2: the oldest valid ticket is the one locked.
    expect(competitionLocks())->toBe([['admission' => $first->id, 'entrant' => $entrant->id]]);

    $sent = lostTicketMailRecorder();

    competitionRevokeTicket($first);

    expect($entrant->refresh()->state)->toBe(EntrantState::Registered)
        ->and(competitionLocks())->toBe([['admission' => $second->id, 'entrant' => $entrant->id]])
        ->and(EntryTicket::withoutBrandScope()->where('entrant_id', $entrant->id)->value('admission_id'))->toBe($second->id)
        ->and(lostTicketMails($sent))->toBe([]);
});

it('takes the member out when the lock is refused because the ticket was no longer theirs', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->id);
    $competition = lostTicketCompetition($eventId, 1);

    $player = (string) Str::ulid();
    $ticket = competitionTicket($eventId, $brand->id, $player);
    $entrant = app(EnterCompetition::class)->handle($competition, lostTicketTeam($brand->id, $eventId, 'Solo', $player));

    // The race ADR-0085 answers with `refused`: the ticket changed hands
    // around the lock (written past Admission's Actions here to stage it),
    // and the next request for it — a rename refreshes every label — is
    // refused, because it is no longer the person's.
    Admission::withoutBrandScope()->whereKey($ticket->id)->update(['holder_user_id' => (string) Str::ulid()]);
    $sent = lostTicketMailRecorder();

    app(UpdateCompetition::class)->handle($competition->refresh(), CompetitionData::from([
        ...competitionAdminPayload($eventId, $competition->discipline_id),
        'name' => 'Main Cup Finals',
        'slug' => $competition->slug,
    ]));

    expect($entrant->refresh()->state)->toBe(EntrantState::Withdrawn)
        ->and($entrant->withdrawal_reason)->toBe(WithdrawalReason::TicketLost)
        ->and(lostTicketMails($sent))->toBe([[$player, RemoveLostTicketHolder::LEFT_DETAIL]]);
});

it('does nothing for a redelivered unlock, a released lock or another module\'s lock', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->id);
    $competition = lostTicketCompetition($eventId, 2);

    $captain = (string) Str::ulid();
    $mate = (string) Str::ulid();
    $captainTicket = competitionTicket($eventId, $brand->id, $captain);
    $mateTicket = competitionTicket($eventId, $brand->id, $mate);
    $team = lostTicketTeam($brand->id, $eventId, 'Zwei', $captain, [$mate]);
    $entrant = app(EnterCompetition::class)->handle($competition, $team);

    $unlock = fn (string $admissionId, string $reason, string $origin = 'competition'): AdmissionUnlocked => new AdmissionUnlocked(
        lockId: (string) Str::ulid(),
        admissionId: $admissionId,
        eventId: $eventId,
        brandId: $brand->id,
        holderUserId: null,
        originModule: $origin,
        lockReason: 'competition_entry',
        referenceId: $entrant->id,
        reason: $reason,
        revocationReasonCode: 'registration_cancelled',
        unlockedAt: now()->toIso8601String(),
    );

    $sent = lostTicketMailRecorder();

    // Released is this module's own doing; another origin's unlock is not ours.
    event($unlock($captainTicket->id, 'released'));
    event($unlock($captainTicket->id, 'revoked', 'commerce'));

    expect($team->refresh()->memberUserIds())->toBe([$captain, $mate])
        ->and($sent->count())->toBe(0);

    competitionRevokeTicket($mateTicket);
    // The same unlock again, as a queue retry would deliver it.
    event($unlock($mateTicket->id, 'revoked'));

    expect($team->refresh()->memberUserIds())->toBe([$captain])
        ->and(lostTicketMails($sent))->toBe([
            [$mate, RemoveLostTicketHolder::LEFT_DETAIL],
            [$captain, RemoveLostTicketHolder::CAPTAIN_DETAIL],
        ]);
});

it('leaves a finished competition alone, because its locks ended with it', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->id);
    $competition = lostTicketCompetition($eventId, 1);

    $player = (string) Str::ulid();
    $ticket = competitionTicket($eventId, $brand->id, $player);
    $entrant = app(EnterCompetition::class)->handle($competition, lostTicketTeam($brand->id, $eventId, 'Solo', $player));

    $competition->forceFill(['status' => CompetitionStatus::Running])->save();
    app(FinishCompetition::class)->handle($competition->refresh());

    $sent = lostTicketMailRecorder();
    competitionRevokeTicket($ticket);

    expect($entrant->refresh()->state)->toBe(EntrantState::Registered)
        ->and($sent->count())->toBe(0);
});

it('leaves the entries of a brand with tournaments switched off as they are', function (): void {
    $brand = $this->withBrand();
    $eventId = competitionPublicEvent($brand->id);
    $competition = lostTicketCompetition($eventId, 1);

    $player = (string) Str::ulid();
    $ticket = competitionTicket($eventId, $brand->id, $player);
    $entrant = app(EnterCompetition::class)->handle($competition, lostTicketTeam($brand->id, $eventId, 'Solo', $player));

    Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('competition'));
    competitionRevokeTicket($ticket);

    expect($entrant->refresh()->state)->toBe(EntrantState::Registered)
        ->and(Admission::withoutBrandScope()->findOrFail($ticket->id)->state)->toBe(AdmissionState::Revoked);
});
