<?php

declare(strict_types=1);

use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Presence\ConnectionState;
use Konventix\Community\Rooms\EventRoomSubject;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Enums\TeamRole;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Entrant;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Rooms\RoomSubjectRegistry;
use Konventix\Platform\Rooms\RoomSubjectType;
use Laravel\Pennant\Feature;
use Spatie\Permission\PermissionRegistrar;

/**
 * Shared fixtures for this module's tests: a projected community account
 * and an admitted participant. Pest helpers are process-global, so the
 * names keep their original prefixes.
 */
function communityWallProfileUpdatedFor(string $userId, string $username, string $visibility = 'internal'): UserProfileUpdated
{
    return new UserProfileUpdated(
        userId: $userId,
        email: $username.'@example.test',
        displayName: 'Ada Lovelace',
        username: $username,
        tagline: null,
        statusEmoji: null,
        socialLinks: [],
        visibility: $visibility,
        listedInAttendees: false,
        locale: 'en',
        updatedAt: now()->toIso8601String(),
    );
}

function communityWallMembershipFor(string $userId, string $brandId): BrandMembershipProfileUpdated
{
    return new BrandMembershipProfileUpdated(
        userId: $userId,
        brandId: $brandId,
        avatarUrl: null,
        bannerUrl: null,
        firstSeenAt: now()->subDays(3)->toIso8601String(),
        updatedAt: now()->toIso8601String(),
    );
}

/**
 * Registers the account (real `User` row for actingAs()), projects a
 * `CommunityProfile` at the given visibility, and projects a
 * `CommunityMember` row on the given brand — a fully resolvable member, so
 * a comment they post has an `authorUsername` the page can render.
 */
function communityWallMakeAccount(string $brandId, ?string $username = null, string $visibility = 'internal'): User
{
    $user = $username === null ? User::factory()->create() : User::factory()->create(['username' => $username]);
    $username ??= $user->username;

    event(new UserRegistered(
        userId: $user->getKey(),
        brandId: $brandId,
        email: $user->email,
        displayName: 'Ada Lovelace',
        username: $username,
        locale: 'en',
        registeredAt: now()->toIso8601String(),
    ));

    event(communityWallProfileUpdatedFor($user->getKey(), $username, $visibility));
    event(communityWallMembershipFor($user->getKey(), $brandId));

    return $user;
}

/**
 * A member the door let in to `$eventId`, arranged the way production
 * arranges it: Admission's `ParticipantAdmitted` (Platform's shared
 * `hubAdmitted()`), which Platform projects into the hub's access and —
 * only where `community` is on — Community into its badge.
 */
function shoutboxActivationAdmitted(string $brandId, string $eventId): User
{
    $user = User::factory()->create();

    event(hubAdmitted($brandId, $user->id, $eventId));

    return $user;
}

/**
 * A report on a shoutbox line as the interactions service stores it
 * (ADR-0076) — written to the table directly, as Platform's models are off
 * limits to other modules. Returns the report's id.
 */
function communityReportOnLine(Message $message, ?string $reporterId = null, ?string $note = null, string $state = 'open', ?string $resolvedBy = null): string
{
    $id = (string) Str::ulid();

    DB::table('interaction_reports')->insert([
        'id' => $id,
        'brand_id' => $message->brand_id,
        'reporter_user_id' => $reporterId ?? (string) Str::ulid(),
        'module' => 'community',
        'subject_type' => 'message',
        'subject_id' => $message->id,
        'event_id' => null,
        'reason' => 'other',
        'note' => $note,
        'state' => $state,
        'resolution' => $state === 'open' ? null : 'none',
        'resolved_by_user_id' => $resolvedBy,
        'resolved_at' => $state === 'open' ? null : now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

/**
 * A fresh room registry with Community's own `event` kind plus the given
 * fixture types, bound for the rest of the test. The application's registry
 * already holds Competition's kinds (slice 2), which a fixture of the same
 * kind would collide with; `RoomAccess` and `RoomResolver` resolve the
 * registry per call, so they see this one.
 */
function roomsFreshRegistry(RoomSubjectType ...$types): RoomSubjectRegistry
{
    $registry = new RoomSubjectRegistry;
    $registry->register(new EventRoomSubject);

    foreach ($types as $type) {
        $registry->register($type);
    }

    app()->instance(RoomSubjectRegistry::class, $registry);

    return $registry;
}

/**
 * Grants one brand-scoped capability the way production does: a role row on
 * the brand's team and an assignment carrying the brand (ADR-0013), and the
 * spatie team left on that brand the way `ResolveBrand` leaves it for a
 * request. Without the team every permission check in the test runs on the
 * null team and answers "no" — so the moderator the hard-gate tests expect
 * to be refused would be refused for want of any permission at all, not by
 * the gate (S15-1). This is the one grant helper the room tests use.
 */
function roomsGrant(User $user, string $brandId, string $permission): User
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($brandId);

    PermissionModel::query()->firstOrCreate(['name' => $permission, 'guard_name' => 'web']);

    $role = Role::query()->create([
        'name' => 'Rooms '.Str::lower(Str::random(6)),
        'guard_name' => 'web',
        'brand_id' => $brandId,
    ]);
    $role->givePermissionTo([$permission]);

    $user->assignRole($role);
    $user->unsetRelation('roles');
    $registrar->forgetCachedPermissions();

    return $user;
}

/**
 * A projected member whose profile carries content a moderator reads: a
 * tagline, a status emoji and one social link. Shared by the profile
 * report and moderation tests (Pest helpers are process-global, and a
 * helper a second file calls lives here, `.ai/rules/tests.md`).
 */
function communityModeratedAccount(string $brandId, string $username, string $tagline = 'Hello there', string $visibility = 'public'): User
{
    $user = communityWallMakeAccount($brandId, $username, $visibility);

    $user->forceFill(['tagline' => $tagline, 'status_emoji' => '🚀', 'social_links' => ['steam' => 'ada-steam']])->save();

    event(new UserProfileUpdated(
        userId: (string) $user->getKey(),
        email: $user->email,
        displayName: 'Ada Lovelace',
        username: $username,
        tagline: $tagline,
        statusEmoji: '🚀',
        socialLinks: ['steam' => 'ada-steam'],
        visibility: $visibility,
        listedInAttendees: false,
        locale: 'en',
        updatedAt: now()->toIso8601String(),
    ));

    return $user;
}

/**
 * A running single-elimination competition of two teams of one real,
 * projected account each, and its one match: what the chat-bridge and
 * desk-inbox tests (0.21.0 slices 4 and 5) need. `community` and
 * `competition` are switched on for the brand. `sides` is slot position =>
 * the side's member. Built from Competition's own factories and helpers
 * (`competitionGeneratedStage()`, `competitionMatchAt()`,
 * `competitionSidesOf()` in competition/tests/Helpers.php, loaded for every
 * process).
 *
 * @param  array<string, mixed>  $competitionAttributes
 * @return array{competition: Competition, match: CompetitionMatch, sides: array<int, User>}
 */
function chatBridgeMatch(Brand $brand, array $competitionAttributes = []): array
{
    $gate = app(ModuleGate::class);

    foreach (['community', 'competition'] as $module) {
        Feature::for($brand)->activate($gate->featureName($module));
    }

    $competition = Competition::factory()->create(['status' => CompetitionStatus::SignupClosed, ...$competitionAttributes]);
    $members = [];

    for ($seed = 1; $seed <= 2; $seed++) {
        $user = communityWallMakeAccount((string) $brand->getKey(), 'side'.$seed.Str::lower(Str::random(5)));
        $team = CompetitionTeam::factory()->forEvent($competition->event_id)->create();

        $member = new CompetitionTeamMember([
            'competition_team_id' => $team->getKey(),
            'user_id' => $user->getKey(),
            'role' => TeamRole::Captain,
        ]);
        $member->forceFill(['brand_id' => $team->brand_id])->save();

        $entrant = Entrant::factory()->create([
            'competition_id' => $competition->getKey(),
            'competition_team_id' => $team->getKey(),
            'seed' => $seed,
        ]);

        $members[(string) $entrant->getKey()] = $user;
    }

    $stage = competitionGeneratedStage($competition);
    $competition->forceFill(['status' => CompetitionStatus::Running])->save();
    $match = competitionMatchAt($stage, 1, 1);

    $sides = [];

    foreach (competitionSidesOf($match) as $position => $entrantId) {
        $sides[$position] = $members[$entrantId];
    }

    return ['competition' => $competition->refresh(), 'match' => $match->refresh(), 'sides' => $sides];
}

/**
 * A projected account holding `$permission` through a role of `$brand`
 * (spatie team = brand id): the tournament desk (`competition.record-results`,
 * a match room's staff) or a community moderator.
 */
function chatBridgeStaff(Brand $brand, string $permission = 'competition.record-results'): User
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($brand->getKey());

    PermissionModel::query()->firstOrCreate(['name' => $permission, 'guard_name' => 'web']);

    $role = Role::query()->create([
        'name' => 'Desk '.Str::random(8),
        'guard_name' => 'web',
        'brand_id' => $brand->getKey(),
    ]);
    $role->givePermissionTo($permission);

    $user = communityWallMakeAccount((string) $brand->getKey(), 'desk'.Str::lower(Str::random(6)));
    $user->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return $user;
}

/**
 * Stands in for the Reverb transport so a test can read what a room change
 * put on the wire. `phpunit.xml` sets `BROADCAST_CONNECTION=null`, which
 * accepts everything and proves nothing. `appId` and `key` are the
 * credentials the request held at the moment of sending (ADR-0025). The
 * `socket` the framework adds to every payload (the sender's socket id,
 * null in a test) is stripped, so an assertion pins the contract's fields
 * and nothing else.
 *
 * Lives here rather than in a `*Test.php`: more than one file uses it
 * (.ai/rules/tests.md).
 */
final class CommunityLiveSpyBroadcaster implements Broadcaster
{
    /** @var list<array{channels: list<string>, event: string, payload: array<string, mixed>, appId: mixed, key: mixed}> */
    public array $sent = [];

    public function auth($request)
    {
        return null;
    }

    public function validAuthenticationResponse($request, $result)
    {
        return null;
    }

    public function broadcast(array $channels, $event, array $payload = []): void
    {
        unset($payload['socket']);

        $this->sent[] = [
            'channels' => array_map(fn ($channel): string => (string) $channel, $channels),
            'event' => (string) $event,
            'payload' => $payload,
            'appId' => config('broadcasting.connections.reverb.app_id'),
            'key' => config('broadcasting.connections.reverb.key'),
        ];
    }

    /**
     * The messages sent under one broadcast name, in order.
     *
     * @return list<array{channels: list<string>, event: string, payload: array<string, mixed>, appId: mixed, key: mixed}>
     */
    public function named(string $event): array
    {
        return array_values(array_filter($this->sent, fn (array $message): bool => $message['event'] === $event));
    }
}

/**
 * Runs a Community Action the way production does — through the dispatcher
 * (ADR-0015), as a system actor, which passes every capability. A test about
 * *authorization* acts as a real user instead (`actingAs()` and
 * `app(ActionDispatcher::class)->dispatch()`).
 */
function communityLiveDispatch(string $action, mixed ...$arguments): mixed
{
    return app(ActionDispatcher::class)->as(Actor::system('community:test'))->dispatch($action, ...$arguments);
}

/**
 * Makes the spy the default broadcast connection for the rest of the test.
 */
function communityLiveSpy(): CommunityLiveSpyBroadcaster
{
    $spy = new CommunityLiveSpyBroadcaster;

    Broadcast::extend('community-live-spy', fn (): CommunityLiveSpyBroadcaster => $spy);

    config([
        'broadcasting.connections.community-live-spy' => ['driver' => 'community-live-spy'],
        'broadcasting.default' => 'community-live-spy',
    ]);

    return $spy;
}

/**
 * A member admitted to `$eventId` on `$brand`, with a community profile so
 * their lines and their presence row carry a name. Admission is arranged the
 * way production arranges it (Platform's `hubAdmitted()`).
 */
function communityLiveAdmitted(Brand $brand, string $eventId, string $name): User
{
    $user = User::factory()->create();

    CommunityProfile::query()->create([
        'id' => $user->id,
        'username' => Str::lower($name).'-'.Str::lower(Str::random(6)),
        'display_name' => $name,
    ]);

    event(hubAdmitted($brand->getKey(), $user->id, $eventId));

    return $user;
}

/**
 * The handle (`username`) `communityLiveAdmitted()` gave this member — the
 * only name a room's payload may carry (ADR-0065, D-CMM-09).
 */
function communityLiveHandle(User $user): string
{
    return (string) CommunityProfile::query()->whereKey($user->id)->value('username');
}

/**
 * Presence is Redis-only; a test that needs it skips on an infrastructure gap
 * (CI's `test:php` job runs Redis beside it, so there it must not skip).
 */
function communityLiveRedisReachable(): bool
{
    try {
        Redis::connection()->ping();

        return true;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Deletes exactly the keys `ConnectionState` wrote for these people and this
 * room, through its own key builders (round-tripping `keys()` into `del()`
 * double-prefixes and deletes nothing).
 */
function communityLiveRedisCleanup(string $brandId, ?Room $room, User ...$users): void
{
    $redis = Redis::connection();

    foreach ($users as $user) {
        $redis->del(ConnectionState::connectionKey($brandId, $user->id));
    }

    if ($room instanceof Room) {
        $redis->del(
            ConnectionState::roomKey($brandId, $room->id),
            ConnectionState::hubKey($brandId, $room->id),
        );
    }
}
