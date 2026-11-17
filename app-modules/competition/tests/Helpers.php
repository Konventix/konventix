<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\RevokeAdmissionsForRegistration;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionLock;
use Konventix\Competition\Actions\GenerateBracket;
use Konventix\Competition\Actions\ReportMatchResult;
use Konventix\Competition\Data\CompetitionPrizesInput;
use Konventix\Competition\Data\MatchReportData;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\MatchHistoryKind;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\ProofPolicy;
use Konventix\Competition\Enums\ReportSource;
use Konventix\Competition\Enums\ResultSubmissionMode;
use Konventix\Competition\Enums\TeamRole;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchHistoryEntry;
use Konventix\Competition\Models\MatchResultReport;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Competition\Models\Stage;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventPublished;
use Konventix\GameOps\Events\GameCatalogued;
use Konventix\GameOps\Events\MatchSessionResultReported;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Data\SponsorChoiceData;
use Konventix\Platform\Data\SponsorDisplayData;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\ProtectedMedia;
use Konventix\Platform\Media\StoreMediaUpload;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Sponsors\SponsorDisplay;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Events\RegistrationSubmitted;
use Laravel\Pennant\Feature;
use Spatie\Permission\PermissionRegistrar;

/**
 * Helpers that more than one file of this module's suite calls. Pest loads
 * every module's tests/Helpers.php from tests/Pest.php, so they exist in
 * every worker of a parallel run; names are process-global across all
 * modules and therefore prefixed `competition` (.ai/rules/tests.md).
 * Helpers declared inside a *Test.php (`compTestEligible`) stay private to
 * that file.
 *
 * This file is created here, once, and only ever appended to: a redeclared
 * name is a fatal error in every worker.
 */

/**
 * An operator with an admin host and a console user holding the given
 * capabilities. Competition's console lives on the operator host (ADR-0029),
 * where no brand resolves — every test that needs a brand-owned row after
 * such a request creates it first.
 *
 * The operator is **the installation's one operator** — the same one
 * `BrandFactory` hangs every brand on, whichever of the two was created
 * first — because every console controller answers 404 for a brand of
 * another operator (`ScopesToOperator`). Pass `$operator` and a distinct
 * `$host` for somebody else's installation: `operators.admin_host` is unique.
 *
 * **The console honours the module gate** (design §9, `ScopesToOperator`): a
 * brand with `competition` off counts as a stranger's and its rows answer
 * 404. So this switches the module on for every brand the operator already
 * has, which is every brand a console test made before calling it. Pass
 * `activateCompetition: false` for a test about the gate itself.
 *
 * @param  list<string>  $permissions
 * @return array{0: Operator, 1: User}
 */
function competitionOperator(array $permissions = [
    'platform.access-admin',
    'competition.view-competitions',
    'competition.manage-competitions',
    'competition.manage-disciplines',
], ?Operator $operator = null, string $host = 'admin.tournaments.test', bool $activateCompetition = true): array
{
    $operator ??= Operator::query()->orderBy('created_at')->orderBy('id')->first() ?? Operator::factory()->create();
    $operator->forceFill(['admin_host' => $host])->save();

    if ($activateCompetition) {
        $feature = app(ModuleGate::class)->featureName('competition');

        foreach (Brand::query()->where('operator_id', $operator->getKey())->get() as $brand) {
            Feature::for($brand)->activate($feature);
        }
    }

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        // Suffixed: roles are unique on (brand_id, name, guard_name), and a
        // test calling this helper more than once for the same operator
        // would otherwise collide on the fixed name.
        'name' => 'Operator Admin '.Str::random(8),
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

/**
 * Stands in for whichever module owns events: the console's event selector
 * is fed through Platform's `ConsoleEventSources`, and Competition keeps no
 * event read model of its own (ADR-0004). Returns the event's ULID.
 */
function competitionConsoleEvent(Brand $brand, string $name = 'SXLan 2027', ?string $eventId = null): string
{
    $eventId ??= (string) Str::ulid();

    app(ConsoleEventSources::class)->add(static fn (?string $brandId): array => [
        ['id' => $eventId, 'name' => $name, 'brandId' => (string) $brand->getKey()],
    ]);

    return $eventId;
}

/**
 * Somebody who may enter (design §5.1, D-CMP-40): a non-revoked admission in
 * their own name for the event. Returns the user's ULID; the admission is
 * `competitionTicket()`'s.
 *
 * **It switches `competition` on for the brand if it is off**, so the
 * presence projection fed by the same issue sees the ticket too (the door,
 * the person search and the demand export still read it). A test about the
 * module gate itself issues its own admission instead.
 *
 * Lives here rather than in a test file because two of this module's files
 * call it: under `--parallel` each worker loads only the files it was handed,
 * so a helper declared in one `*Test.php` does not exist in the worker
 * running the other (.ai/rules/tests.md).
 */
function competitionEligibleUser(string $eventId, string $brandId, ?string $userId = null): string
{
    $userId ??= (string) Str::ulid();

    competitionTicket($eventId, $brandId, $userId);

    return $userId;
}

/**
 * A ticket in this person's own name for the event, as Admission holds it
 * and announces it. Since ADR-0085 the gate asks Platform's `TicketHolding`,
 * which Admission answers from its own `admissions` rows, and an entry locks
 * that very row — so the admission is real (Admission's factory, which a
 * test may use; ADR-0004 binds `src/`), bought by its holder and issued for
 * a registration of its own, and `AdmissionIssued` tells Competition's
 * presence projection about it. Returns the admission.
 */
function competitionTicket(string $eventId, string $brandId, string $holderUserId, ?string $buyerUserId = null): Admission
{
    $brand = Brand::query()->withoutGlobalScopes()->find($brandId);

    if ($brand !== null) {
        Feature::for($brand)->activate(app(ModuleGate::class)->featureName('competition'));
    }

    $reference = strtoupper(Str::random(4)).'-'.strtoupper(Str::random(4));

    /** @var Admission $admission */
    $admission = Admission::factory()->forRegistration((string) Str::ulid())->assigned($holderUserId)->create([
        'brand_id' => $brandId,
        'event_id' => $eventId,
        'buyer_user_id' => $buyerUserId ?? $holderUserId,
        'role' => 'attendee',
    ]);

    event(new AdmissionIssued(
        admissionId: $admission->id,
        registrationId: (string) $admission->registration_id,
        eventId: $eventId,
        brandId: $brandId,
        role: 'attendee',
        holderUserId: $holderUserId,
        issuedAt: now()->toIso8601String(),
        buyerUserId: $buyerUserId ?? $holderUserId,
        ticketReference: $reference,
    ));

    return $admission;
}

/**
 * The ticket ends the way a refund or a cancellation ends it: Admission's
 * `RevokeAdmissionsForRegistration`, dispatched as its own listener on
 * `RegistrationCancelled` dispatches it, revokes every admission of the
 * registration, emits `AdmissionRevoked` and releases their locks with
 * `AdmissionUnlocked` (`revoked`) — the path D-CMP-39 reacts to. The
 * Action rather than the event, so Registration's own cancellation mail
 * stays out of a test that replaces Messaging's sender.
 */
function competitionRevokeTicket(Admission $admission): void
{
    app(ActionDispatcher::class)->as(Actor::system('admission:revoke-for-registration'))->dispatch(
        RevokeAdmissionsForRegistration::class,
        registrationId: (string) $admission->registration_id,
        revokedByUserId: null,
    );
}

/**
 * The locks Admission holds for this module, as (admission => entrant)
 * pairs, oldest first — what a test asserts about ADR-0085's requests.
 *
 * @return list<array{admission: string, entrant: string}>
 */
function competitionLocks(?string $admissionId = null): array
{
    return AdmissionLock::withoutBrandScope()
        ->where('origin_module', 'competition')
        ->when($admissionId !== null, fn ($query) => $query->where('admission_id', $admissionId))
        ->orderBy('created_at')
        ->orderBy('id')
        ->get()
        ->map(fn (AdmissionLock $lock): array => ['admission' => $lock->admission_id, 'entrant' => $lock->reference_id])
        ->all();
}

/**
 * Somebody with a confirmed registration for the event, arriving through
 * Registration's contract events. **That opens no gate any more** (D-CMP-40):
 * the entry gate reads tickets. The registration projection
 * (`competition_eligible_registrations`) is still maintained and erased, and
 * its tests, and only they, start from here. Returns the user's ULID.
 */
function competitionConfirmedRegistrant(string $eventId, string $brandId, ?string $userId = null): string
{
    $userId ??= (string) Str::ulid();
    $registrationId = (string) Str::ulid();

    event(new RegistrationSubmitted(
        registrationId: $registrationId,
        registrationTypeId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brandId,
        registrantUserId: $userId,
        settlement: 'free',
        confirmationGate: 'on_submit',
        submittedAt: now()->toIso8601String(),
    ));

    event(new RegistrationConfirmed(
        registrationId: $registrationId,
        registrationTypeId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brandId,
        registrantUserId: $userId,
        confirmedAt: now()->toIso8601String(),
        grants: [],
    ));

    return $userId;
}

/**
 * A name in Competition's own read model (design §10), projected the only
 * way it ever is: from Identity's `UserProfileUpdated`. No test in this
 * module writes `competition_participant_profiles` by hand, and none imports
 * Identity's `User` — which is exactly what the third acceptance criterion of
 * #297 asks for.
 */
function competitionParticipantName(string $userId, string $displayName, string $username): void
{
    event(new UserProfileUpdated(
        userId: $userId,
        email: $username.'@example.test',
        displayName: $displayName,
        username: $username,
        tagline: null,
        statusEmoji: null,
        socialLinks: [],
        visibility: 'internal',
        listedInAttendees: true,
        locale: 'de',
        updatedAt: now()->toIso8601String(),
    ));
}

/**
 * A competition, a field of `$entrants` entrants seeded 1..n, and a real
 * roster behind each one (design §8, §11).
 *
 * The rosters are the point. Reporting, confirming and disputing are
 * membership rights rather than capabilities (§11), so a test of §8 that used
 * entrants without members would prove the happy path only by skipping the
 * guard that decides who may speak for a side. One member per team, made
 * captain, because §8 never asks for more than one.
 *
 * Lives here rather than in a test file because both of §8's test files call
 * it: under `--parallel` each worker loads only the files it was handed
 * (.ai/rules/tests.md).
 *
 * @param  array<string, mixed>  $competitionAttributes
 * @return array{0: Competition, 1: list<Entrant>, 2: array<string, string>} the
 *                                                                           competition, the field in seed order, and entrant ULID => its member's user ULID
 */
function competitionFieldWithRosters(int $entrants, array $competitionAttributes = []): array
{
    // `SignupClosed` unless the caller says otherwise: the field is made
    // here, not through signup, and §4 draws the bracket only once signup is
    // closed (`GuardsCompetitionLifecycle`).
    $competition = Competition::factory()->create(['status' => CompetitionStatus::SignupClosed, ...$competitionAttributes]);

    $field = [];
    $members = [];

    for ($seed = 1; $seed <= $entrants; $seed++) {
        $team = CompetitionTeam::factory()->forEvent($competition->event_id)->create();

        $userId = (string) Str::ulid();

        $member = new CompetitionTeamMember([
            'competition_team_id' => $team->getKey(),
            'user_id' => $userId,
            'role' => TeamRole::Captain,
        ]);
        $member->forceFill(['brand_id' => $team->brand_id])->save();

        $entrant = Entrant::factory()->create([
            'competition_id' => $competition->getKey(),
            'competition_team_id' => $team->getKey(),
            'seed' => $seed,
        ]);

        $field[] = $entrant;
        $members[$entrant->getKey()] = $userId;
    }

    return [$competition, $field, $members];
}

/**
 * A generated stage over a competition's field: the bracket, its slots and
 * its progression graph, exactly as the desk would draw it.
 */
function competitionGeneratedStage(Competition $competition, string $format = 'single_elimination'): Stage
{
    $stage = Stage::factory()->format($format)->create(['competition_id' => $competition->getKey()]);

    app(GenerateBracket::class)->handle($stage);

    return $stage->refresh();
}

/**
 * One match of a stage, by the coordinates the generator gave it.
 */
function competitionMatchAt(Stage $stage, int $round, int $position): CompetitionMatch
{
    /** @var CompetitionMatch $match */
    $match = CompetitionMatch::query()
        ->where('stage_id', $stage->getKey())
        ->where('round', $round)
        ->where('position', $position)
        ->firstOrFail();

    return $match;
}

/**
 * A match's sides as `position => entrant ULID`, unfilled slots left out.
 *
 * Tests read the sides out rather than assuming which seed the generator put
 * where: the seeding construction is `BracketMathematicsTest`'s subject, and a
 * §8 test that hard-coded it would fail for the wrong reason if it ever
 * changed.
 *
 * @return array<int, string>
 */
function competitionSidesOf(CompetitionMatch $match): array
{
    $sides = [];

    foreach (MatchSlot::query()->where('competition_match_id', $match->getKey())->orderBy('position')->get() as $slot) {
        if ($slot->entrant_id !== null) {
            $sides[$slot->position] = (string) $slot->entrant_id;
        }
    }

    return $sides;
}

/**
 * An event Competition knows to be public (design §10), learned the only way
 * it ever is: Event's `EventCreated`, then `EventPublished` (ADR-0004). Every
 * participant write refuses a competition of an event that is not public, the
 * tournament pages' own rule (final review fix wave B, item 3), so a test of
 * such a write needs one. Returns the event's ULID; pass one to publish an
 * event a competition already points at. Idempotent per brand and event.
 */
function competitionPublicEvent(string $brandId, ?string $eventId = null): string
{
    $eventId ??= (string) Str::ulid();

    event(new EventCreated(
        eventId: $eventId,
        brandId: $brandId,
        slug: 'event-'.strtolower($eventId),
        name: 'SXLan '.substr($eventId, -4),
        startsAt: '2026-11-20 10:00:00',
        endsAt: '2026-11-22 18:00:00',
        timezone: 'Europe/Berlin',
        predecessorEventId: null,
    ));

    event(new EventPublished(
        eventId: $eventId,
        brandId: $brandId,
        publishedAt: '2026-10-01T10:00:00+00:00',
    ));

    return $eventId;
}

/**
 * An event the page-builder blocks may name (D-CMP-46): created and published
 * like `competitionPublicEvent()`, with the visibility `EventCreated` carries
 * (`public`, or `unlisted` for the event a listing must not name) and a name
 * a test can read back. Returns the event's ULID.
 */
function competitionListedEvent(string $brandId, string $name = 'SXLan 2027', string $visibility = 'public', bool $published = true): string
{
    $eventId = (string) Str::ulid();

    event(new EventCreated(
        eventId: $eventId,
        brandId: $brandId,
        slug: 'event-'.strtolower($eventId),
        name: $name,
        startsAt: '2026-11-20 10:00:00',
        endsAt: '2026-11-22 18:00:00',
        timezone: 'Europe/Berlin',
        predecessorEventId: null,
        visibility: $visibility,
    ));

    if ($published) {
        event(new EventPublished(
            eventId: $eventId,
            brandId: $brandId,
            publishedAt: '2026-10-01T10:00:00+00:00',
        ));
    }

    return $eventId;
}

/**
 * The competition console form's payload (design §9), with sane defaults for
 * every field so a test only names the ones it cares about. Lives here
 * rather than in `CompetitionAdminTest.php` because `CompetitionDeadlineTest.php`
 * calls it too (.ai/rules/tests.md).
 */
function competitionAdminPayload(string $eventId, string $disciplineId, array $overrides = []): array
{
    return array_merge([
        'eventId' => $eventId,
        'disciplineId' => $disciplineId,
        'name' => 'Main Cup',
        'slug' => 'main-cup',
        'description' => null,
        'rules' => null,
        'maxEntrants' => 16,
        'signupOpensAt' => null,
        'signupClosesAt' => null,
        'startsAt' => null,
        'stageName' => 'Playoffs',
        'stageFormat' => 'single_elimination',
        'stageSettings' => null,
        'checkInMode' => 'none',
        'checkInOpensMinutesBefore' => 60,
        'requiresEventCheckIn' => false,
        'resultSubmissionMode' => 'desk_only',
        'proofPolicy' => 'none',
    ], $overrides);
}

/**
 * The bytes of a 1x1 PNG: what `competitionStoredProof()` stores and what the
 * proof routes must hand back.
 */
function competitionProofBytes(): string
{
    return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
}

/**
 * A real account on an entrant's roster. `competitionFieldWithRosters()` makes
 * its captains bare ULIDs, which cannot sign in; the proof routes need an
 * account (#322).
 */
function competitionProofMember(Entrant $entrant): User
{
    $user = User::factory()->create();

    $member = new CompetitionTeamMember([
        'competition_team_id' => $entrant->competition_team_id,
        'user_id' => (string) $user->getKey(),
        'role' => TeamRole::Member,
    ]);
    $member->forceFill(['brand_id' => $entrant->brand_id])->save();

    return $user;
}

/**
 * A proof stored the way `StoreProofImage` stores one: protected media on the
 * brand's media disk. The caller fakes the disk (`Storage::fake('media')`).
 */
function competitionStoredProof(string $brandId, ?string $uploadedByUserId = null): string
{
    $path = tempnam(sys_get_temp_dir(), 'kvx');
    file_put_contents($path, competitionProofBytes());

    return app(ProtectedMedia::class)->store(
        $brandId,
        new UploadedFile($path, 'proof.png', 'image/png', null, true),
        MediaAccess::Protected,
        $uploadedByUserId,
    );
}

/**
 * A four-entrant bracket whose first match carries a report of side 1 (16 : 9)
 * with a proof attached. The event is public, so the participant pages and
 * routes answer.
 *
 * @param  array<string, mixed>  $competitionAttributes
 * @return array{0: Competition, 1: CompetitionMatch, 2: array<int, string>, 3: string, 4: array<string, string>}
 */
function competitionMatchWithProof(string $brandId, array $competitionAttributes = []): array
{
    [$competition, , $members] = competitionFieldWithRosters(4, [
        'event_id' => competitionPublicEvent($brandId),
        'result_submission_mode' => ResultSubmissionMode::Participants,
        'proof_policy' => ProofPolicy::Optional,
        ...$competitionAttributes,
    ]);

    $match = competitionMatchAt(competitionGeneratedStage($competition), 1, 1);
    $sides = competitionSidesOf($match);
    $proof = competitionStoredProof($brandId, $members[$sides[1]]);

    /** @var Entrant $entrant */
    $entrant = Entrant::query()->findOrFail($sides[1]);

    app(ReportMatchResult::class)->handle(
        $match,
        $entrant,
        new MatchReportData(scores: [1 => 16, 2 => 9], proofMediaId: $proof),
        $members[$sides[1]],
    );

    return [$competition, $match->refresh(), $sides, $proof, $members];
}

/**
 * A running two-entrant competition with its one generated match and a real
 * account on each side — what the room tests act as (spec A3.2). Members are
 * created with the roster's own ULIDs so `actingAs()` works.
 *
 * @return array{competition: Competition, match: CompetitionMatch, entrantA: Entrant, entrantB: Entrant, sideA: User, sideB: User}
 */
function competitionRoomMatch(CompetitionStatus $status = CompetitionStatus::Running): array
{
    [$competition, , $members] = competitionFieldWithRosters(2);
    $stage = competitionGeneratedStage($competition);
    $match = competitionMatchAt($stage, 1, 1);
    $sides = competitionSidesOf($match);

    $competition->forceFill(['status' => $status])->save();

    return [
        'competition' => $competition->refresh(),
        'match' => $match->refresh(),
        'entrantA' => Entrant::query()->findOrFail($sides[1]),
        'entrantB' => Entrant::query()->findOrFail($sides[2]),
        'sideA' => User::factory()->create(['id' => $members[$sides[1]]]),
        'sideB' => User::factory()->create(['id' => $members[$sides[2]]]),
    ];
}

/**
 * Another active entrant of the competition, playing in none of the given
 * match's slots — the spectator the match room must not let in. Returns the
 * captain's account.
 */
function competitionRoomEntrant(Competition $competition): User
{
    $user = User::factory()->create();
    $team = CompetitionTeam::factory()->forEvent($competition->event_id)->create();

    $member = new CompetitionTeamMember([
        'competition_team_id' => $team->getKey(),
        'user_id' => $user->id,
        'role' => TeamRole::Captain,
    ]);
    $member->forceFill(['brand_id' => $team->brand_id])->save();

    Entrant::factory()->create(['competition_id' => $competition->getKey(), 'competition_team_id' => $team->getKey()]);

    return $user;
}

/**
 * One brand-scoped capability, granted the way production does (ADR-0013).
 * Delegates to Community's `roomsGrant()` — the one grant helper the room
 * tests share, which also sets the permissions team (pre-flight A6/S15-1).
 */
function competitionRoomGrant(User $user, string $brandId, string $permission): User
{
    return roomsGrant($user, $brandId, $permission);
}

/**
 * What GameOps' engine definition publishes per mode (A2, #780): a `cs2`
 * mode is run on a server, needs a pool and Steam; a `manual` one offers
 * nothing.
 *
 * @return array{automated: bool, reportsResults: bool, maps: string, sides: int|null, requiredAccount: string|null, joinScheme: string|null}
 */
function pickerTestCapabilities(string $engine = 'cs2'): array
{
    return $engine === 'cs2'
        ? ['automated' => true, 'reportsResults' => true, 'maps' => 'pool_at_least_best_of', 'sides' => 2, 'requiredAccount' => 'steam', 'joinScheme' => 'steam_connect']
        : ['automated' => false, 'reportsResults' => false, 'maps' => 'none', 'sides' => null, 'requiredAccount' => null, 'joinScheme' => null];
}

/**
 * Announces a game the way GameOps does (`GameCatalogued`), so Competition's
 * catalogue projection holds it, each mode with the engine's capabilities;
 * returns the game id.
 */
function pickerTestAnnounce(string $brandId, ?string $gameId = null, string $name = 'Counter-Strike 2', string $engine = 'cs2'): string
{
    $gameId ??= (string) Str::ulid();
    $capabilities = pickerTestCapabilities($engine);

    event(new GameCatalogued(
        gameId: $gameId,
        brandId: $brandId,
        name: $name,
        slug: Str::slug($name),
        iconMediaId: null,
        engine: $engine,
        modes: [
            ['key' => 'competitive', 'name' => 'Competitive 5v5', 'teamSize' => 5, 'capabilities' => $capabilities],
            ['key' => 'wingman', 'name' => 'Wingman 2v2', 'teamSize' => 2, 'capabilities' => $capabilities],
        ],
    ));

    return $gameId;
}

/**
 * A running single-elimination competition of four with rosters, its first
 * match scheduled, `competition` on for the brand and the discipline's
 * game-server mode set (0.21.0 spec A8). Participants report by default —
 * `sides_confirm` needs them to.
 *
 * @param  array<string, mixed>  $competitionAttributes
 * @return array{competition: Competition, match: CompetitionMatch, sides: array<int, string>, members: array<string, string>}
 */
function serverResultMatch(Brand $brand, array $competitionAttributes = [], string $disciplineMode = 'automatic'): array
{
    Feature::for($brand)->activate(app(ModuleGate::class)->featureName('competition'));

    [$competition, , $members] = competitionFieldWithRosters(4, ['result_submission_mode' => 'participants', ...$competitionAttributes]);
    Discipline::withoutBrandScope()->whereKey($competition->discipline_id)->update(['game_server_results' => $disciplineMode]);

    $stage = competitionGeneratedStage($competition);
    $competition->forceFill(['status' => CompetitionStatus::Running])->save();

    $match = competitionMatchAt($stage, 1, 1);
    $match->forceFill(['state' => MatchState::Scheduled, 'scheduled_at' => now()->addMinutes(10)])->save();

    return ['competition' => $competition->refresh(), 'match' => $match->refresh(), 'sides' => competitionSidesOf($match), 'members' => $members];
}

/**
 * GameOps' `MatchSessionResultReported` as GameOps emits it: maps won per
 * entrant ULID.
 *
 * @param  array<string, int>  $scores
 */
function serverResultReported(CompetitionMatch $match, array $scores, ?string $winner, string $at = '2026-11-21T19:42:10+00:00'): MatchSessionResultReported
{
    return new MatchSessionResultReported('01JSESSION0000000000000000', $match->id, $match->brand_id, $scores, $winner, [], $at);
}

/**
 * The match's timeline as its kinds, oldest first.
 *
 * @return list<string>
 */
function serverResultHistory(CompetitionMatch $match): array
{
    return MatchHistoryEntry::withoutBrandScope()
        ->where('competition_match_id', $match->id)
        ->orderBy('created_at')
        ->orderBy('id')
        ->pluck('kind')
        ->map(fn ($kind): string => $kind instanceof MatchHistoryKind ? $kind->value : (string) $kind)
        ->values()
        ->all();
}

/**
 * The match's game-server report, if one is pending.
 */
function serverResultPending(CompetitionMatch $match): ?MatchResultReport
{
    /** @var MatchResultReport|null */
    return MatchResultReport::withoutBrandScope()
        ->where('competition_match_id', $match->id)
        ->where('source', ReportSource::GameServer->value)
        ->whereNull('superseded_at')
        ->first();
}

/**
 * A real image in `$brand`'s media library, uploaded through Platform's own
 * action, for a prize picture (competition sponsors and prizes design
 * D-CSP-02). The caller fakes the media disk first (`Storage::fake('media')`).
 */
function competitionPrizePicture(Brand $brand): string
{
    return (string) app(StoreMediaUpload::class)->handle(
        brandId: (string) $brand->getKey(),
        file: UploadedFile::fake()->image('prize-'.Str::lower(Str::random(6)).'.png', 400, 300),
        altText: null,
        uploadedByUserId: null,
    )->getKey();
}

/**
 * The prize form for `$rows`, each row filled with defaults it does not name.
 *
 * @param  array<string, mixed>  ...$rows
 */
function competitionPrizes(array ...$rows): CompetitionPrizesInput
{
    return CompetitionPrizesInput::validateAndCreate(['prizes' => array_map(static fn (array $row): array => [
        'placement' => '1. Platz',
        'prize' => '50 € Gutschein',
        'description' => null,
        'imageMediaId' => null,
        'sponsorId' => null,
        ...$row,
    ], $rows)]);
}

/** A sponsor as Sponsoring would hand it to Competition. */
function competitionSponsorDisplay(string $id, string $name): SponsorDisplayData
{
    return new SponsorDisplayData(id: $id, name: $name, url: 'https://'.Str::slug($name).'.example', logoUrl: "https://cdn.test/{$id}.png", logoDarkUrl: null);
}

/**
 * Binds a `SponsorDisplay` that answers from fixed lists, so Competition's
 * tests need no Sponsoring rows (ADR-0004 seen from the test side).
 * `$visible` is keyed by sponsor id, `$byCompetition` by competition id.
 *
 * @param  list<SponsorChoiceData>  $choices
 * @param  array<string, SponsorDisplayData>  $visible
 * @param  array<string, list<SponsorDisplayData>>  $byCompetition
 */
function competitionFakeSponsorDisplay(array $choices = [], array $visible = [], array $byCompetition = []): SponsorDisplay
{
    $fake = new class($choices, $visible, $byCompetition) implements SponsorDisplay
    {
        /**
         * @param  list<SponsorChoiceData>  $choiceList
         * @param  array<string, SponsorDisplayData>  $visibleById
         * @param  array<string, list<SponsorDisplayData>>  $competitionSponsors
         */
        public function __construct(
            private readonly array $choiceList,
            private readonly array $visibleById,
            private readonly array $competitionSponsors,
        ) {}

        public function choices(string $brandId): array
        {
            return $this->choiceList;
        }

        public function forIds(string $brandId, string $eventId, array $sponsorIds, CarbonInterface $now): array
        {
            return array_intersect_key($this->visibleById, array_flip($sponsorIds));
        }

        public function forCompetitions(string $brandId, string $eventId, array $competitionIds, CarbonInterface $now): array
        {
            $result = [];

            foreach ($competitionIds as $competitionId) {
                $result[$competitionId] = $this->competitionSponsors[$competitionId] ?? [];
            }

            return $result;
        }
    };

    app()->instance(SponsorDisplay::class, $fake);

    return $fake;
}

/**
 * Dispatches `$action` as a signed-in person holding no capability and
 * asserts the whole refusal (ADR-0015 "Denials"): `AuthorizationDenied`, an
 * audited `authorization.denied` naming the Action and its capability, and
 * the `authorization.denied` WARNING log record - `eventAssertDenied()`'s
 * twin. For an inner Action (`platform.authenticated` + `SystemOnly`) the
 * person passes the capability and is refused by the row rule: the same three
 * records.
 */
function competitionAssertDenied(string $action, mixed ...$arguments): void
{
    Log::spy();

    $user = User::factory()->create();
    test()->actingAs($user);

    expect(fn () => app(ActionDispatcher::class)->dispatch($action, ...$arguments))->toThrow(AuthorizationDenied::class);

    $audit = DB::table('audit_log_entries')
        ->where('action', 'authorization.denied')
        ->where('actor_id', (string) $user->getKey())
        ->get()
        ->first(fn (object $row): bool => (json_decode((string) $row->context, true)['action'] ?? null) === $action);

    expect($audit)->not->toBeNull()
        ->and($audit->actor_type)->toBe('user')
        ->and(json_decode((string) $audit->context, true)['capability'])->toBe($action::capability()->value);

    assertAuthorizationDeniedLogged($action);
}

/**
 * Which actors wrote to `$tables` while `$act` ran (ADR-0015 step 4, addendum
 * 6): the distinct ids `ActorContext` held at every insert, update and
 * delete on those tables, `'none'` where nobody was acting. Resources'
 * `resourcesActorsWriting()` with this module's prefix (Pest helpers are
 * process-global, .ai/rules/tests.md).
 *
 * @param  list<string>  $tables
 * @return list<string>
 */
function competitionActorsWriting(array $tables, Closure $act): array
{
    $seen = [];
    $pattern = '/^(insert into|update|delete from)\s+"?('.implode('|', array_map(fn (string $table): string => preg_quote($table, '/'), $tables)).')"?\s/i';

    DB::listen(function ($query) use (&$seen, $pattern): void {
        if (preg_match($pattern, $query->sql) === 1) {
            $seen[] = app(ActorContext::class)->current()?->id ?? 'none';
        }
    });

    $act();

    return array_values(array_unique($seen));
}

/**
 * What the console middleware does for a request, for tests that dispatch
 * without going through HTTP (ADR-0015): the permission team (the operator's,
 * or the active brand's for a brand user), the person signed in, the console
 * scope resolved and, for a brand user, activated on `$activeBrandId`.
 */
function competitionConsoleSignIn(Operator $operator, User $user, ?string $activeBrandId = null): void
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($activeBrandId ?? $operator->getKey());
    $registrar->forgetCachedPermissions();

    test()->actingAs($user->fresh());

    $scope = app(ConsoleScope::class);
    $scope->resolve($operator, $user);

    if ($activeBrandId !== null) {
        $scope->activate($activeBrandId);
    }
}

/**
 * A token API world for Competition (#666): an operator with an API host and
 * a token holding `$permissions` (view and manage competitions and manage
 * disciplines by default), the brand `sxlan` with the module on, an event of
 * that brand the console's event picker knows, and a discipline. Helper names
 * are prefixed `competitionApi`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 *
 * @param  list<string>|null  $permissions
 * @return array{secret: string, brand: Brand, operator: Operator, eventId: string, discipline: Discipline}
 */
function competitionApiWorld(?array $permissions = null): array
{
    $permissions ??= ['competition.view-competitions', 'competition.manage-competitions', 'competition.manage-disciplines'];
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    test()->activateModule('competition', $brand);
    $eventId = competitionConsoleEvent($brand);
    $discipline = Discipline::factory()->create(['name' => 'Rocket Cars', 'slug' => 'rocket-cars']);

    return ['secret' => $secret, 'brand' => $brand, 'operator' => $operator, 'eventId' => $eventId, 'discipline' => $discipline];
}

/**
 * A second brand of the same operator with Competition on, its event and a
 * discipline of its own, for "another brand's row is not there".
 *
 * @return array{brand: Brand, eventId: string, discipline: Discipline}
 */
function competitionApiOtherBrand(Operator $operator, string $slug = 'other'): array
{
    $before = app(BrandContext::class)->current();
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => $slug]);
    app(BrandContext::class)->set($brand);
    test()->activateModule('competition', $brand);
    $eventId = competitionConsoleEvent($brand, 'Other Fest');
    $discipline = Discipline::factory()->create(['name' => 'Pinball', 'slug' => 'pinball']);
    app(BrandContext::class)->set($before);

    return ['brand' => $brand, 'eventId' => $eventId, 'discipline' => $discipline];
}

function competitionApiPath(string $tail, string $brand = 'sxlan'): string
{
    return apiUrl("brands/{$brand}/{$tail}");
}

/**
 * The whole write body of a competition: the console form's payload
 * (`competitionAdminPayload()`).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function competitionApiBody(string $eventId, string $disciplineId, array $overrides = []): array
{
    return competitionAdminPayload($eventId, $disciplineId, $overrides);
}

/**
 * The `competition.*` audit entries written so far, by action.
 *
 * @return list<string>
 */
function competitionApiAudited(): array
{
    return DB::table('audit_log_entries')->where('action', 'like', 'competition.%')->orderBy('occurred_at')->orderBy('id')->pluck('action')->all();
}

/**
 * Records every send request Messaging would be asked for.
 *
 * @return ArrayObject<int, SendMessageRequest>
 */
function competitionApiMessageRecorder(): ArrayObject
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

/** A competition of the world's brand and event, with its first stage. */
function competitionApiDraft(string $eventId, CompetitionStatus $status = CompetitionStatus::Draft, array $attributes = []): Competition
{
    $competition = Competition::factory()->forEvent($eventId)->status($status)->create([
        'discipline_id' => Discipline::query()->value('id'), 'name' => 'Main Cup', 'slug' => 'main-cup', 'signup_opens_at' => null, 'signup_closes_at' => null, 'starts_at' => null, ...$attributes,
    ]);
    Stage::factory()->create(['competition_id' => $competition->getKey(), 'sequence' => 1]);

    return $competition;
}

/** @return array<string, mixed> */
function competitionBoardPlan(array $overrides = []): array
{
    return ['turnaroundMinutes' => 30, 'reserveMinutes' => 10, 'calibrate' => false, 'plannedStartsAt' => '2026-11-21T14:00:00+00:00', 'notes' => 'Doors at 13:00', 'roundOverrides' => ['winners|1' => ['turnaround' => 45]], ...$overrides];
}

/** @return array<string, mixed> */
function competitionBoardPause(string $eventId, array $overrides = []): array
{
    return ['eventId' => $eventId, 'label' => 'Dinner', 'startsAt' => '2026-11-21T18:00:00+00:00', 'endsAt' => '2026-11-21T19:00:00+00:00', 'kind' => 'stop', ...$overrides];
}
