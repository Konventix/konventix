<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Actions\RotateEntranceSigningKey;
use Konventix\Admission\Data\EntranceSearchResultData;
use Konventix\Admission\Doors\EntranceSearchResults;
use Konventix\Admission\Enums\ReentryPolicy;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Http\Middleware\EnsureEntranceDevice;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Models\EntranceSigningKey;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\LabelStation;
use Konventix\Admission\Models\Person;
use Konventix\Admission\Models\RegistrationSummary;
use Konventix\Admission\Queries\EntranceAdmissionSearchQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Resources\Events\ResourceBookingConfirmed;
use Spatie\Permission\PermissionRegistrar;

/**
 * Shared fixtures for this feature's admission tests (#72). Every function
 * here is process-global (.ai/rules/tests.md) and prefixed `ticket` — the
 * admission module already owns `badgeTestOperator()`, file-local to
 * BadgeDocumentTest.php, so this prefix keeps these names apart from that
 * one and from every other module's Helpers.php the suite loads into the
 * same worker.
 *
 * None of these set the ambient brand context — call `$this->withBrand()`
 * with the `Brand` a helper hands back, the way every other module's
 * Helpers.php does; a plain `function` cannot reach the protected
 * `TestCase::withBrand()` itself.
 */

/**
 * A brand tied to a specific operator, for tests that need to control what
 * the ticket footer's operator line and the forensic watermark's legal-name
 * line say. `$this->withBrand()` alone would work too, but its operator is
 * whichever random one `BrandFactory` reuses or mints — not something a
 * ticket test can assert against on purpose.
 */
function ticketOperatorBrand(array $operatorAttributes = [], array $brandAttributes = []): Brand
{
    $operator = Operator::factory()->create($operatorAttributes);

    return Brand::factory()->for($operator)->create($brandAttributes);
}

/**
 * Admission's own read model of one event (§13 amendment "planning: the
 * calendar builder moves to Platform..."), keyed by `[brand_id, event_id]`
 * the way `registration_event_summaries` is. No factory ships with the
 * model — it exists only through its own projector — so tests build the
 * row directly, the same way Registration's `Registrant` and Messaging's
 * `Recipient` rows are built by the modules that read Identity's
 * projection.
 */
function ticketEventSummary(Brand $brand, string $eventId, array $overrides = []): EventSummary
{
    $summary = new EventSummary(array_merge([
        'event_id' => $eventId,
        'name' => 'Kon Fest 2026',
        'slug' => 'kon-fest-2026',
        'starts_at' => Carbon::parse('2026-10-16 10:00:00', 'Europe/Berlin'),
        'ends_at' => Carbon::parse('2026-10-18 18:00:00', 'Europe/Berlin'),
        'timezone' => 'Europe/Berlin',
        'venue_label' => 'Halle 3, Musterstadt',
    ], $overrides));

    // Explicit brand (ADR-0010), not the mass-assignable set: `brand_id` is
    // deliberately absent from EventSummary::$fillable — BelongsToBrand
    // stamps it from ambient context on `creating`, never from caller
    // input — so `create([...'brand_id'...])` throws under
    // Model::shouldBeStrict(). Mirrors IssueAdmissionToken::rotate()'s
    // `$entry->forceFill(['brand_id' => ...])->save()`.
    $summary->forceFill(['brand_id' => $brand->id])->save();

    return $summary;
}

/**
 * A holder, projected the way Admission's own people read model is (§13
 * amendment "the holder-name fallback drops the billing recipient"). No
 * factory ships with the model, matching `Registrant`/`Recipient`. The
 * email and the handle are derived from the id rather than fixed, so a
 * test creating several people never collides on a possible unique
 * index; a test asserting a handle passes its own.
 */
function ticketPerson(array $overrides = []): Person
{
    $id = (string) Str::ulid();

    return Person::query()->create(array_merge([
        'id' => $id,
        'display_name' => 'Erika Musterfrau',
        'username' => 'holder-'.strtolower(substr($id, -8)),
        'email' => sprintf('holder+%s@example.test', strtolower($id)),
    ], $overrides));
}

/**
 * One admission for the given event, holding either a specific `$holder`
 * or none at all — pass `null` for the unclaimed case the badge already
 * prints as "Unassigned" and the ticket must too.
 */
function ticketAdmissionFor(string $eventId, ?Person $holder = null, array $overrides = []): Admission
{
    return Admission::factory()->create(array_merge([
        'event_id' => $eventId,
        'holder_user_id' => $holder?->id,
    ], $overrides));
}

/**
 * An active Ed25519 signing key for the brand (ADR-0033) — every render
 * that reaches `IssueAdmissionToken::current()` needs one, or minting
 * fails loudly with "run admission:rotate-signing-key first".
 */
function ticketSigningKey(Brand $brand): EntranceSigningKey
{
    return app(RotateEntranceSigningKey::class)->handle($brand->id);
}

/**
 * A minimal `$page` array shaped like `TicketDocumentRenderer::
 * pageDataFor()`'s return value, for a test that renders the ticket page or
 * document Blade views directly rather than going through the renderer and
 * dompdf — the watermark layers' document order (§4.3) is a property of the
 * view's markup, not of anything the renderer or the database contributes,
 * so a test pinning it needs no brand, admission or database row at all.
 */
function ticketPageFixture(array $overrides = []): array
{
    return array_merge([
        'brandLogo' => null,
        'eventName' => 'Kon Fest 2026',
        'eventWhen' => 'Oct 16, 2026, 10:00 – Oct 18, 2026, 18:00 (Europe/Berlin)',
        'venueLabel' => 'Halle 3, Musterstadt',
        'holderName' => 'Erika Musterfrau',
        'role' => 'crew',
        'validRange' => 'All event days',
        'seatLabel' => null,
        // ADR-0066 §9.3: what the door will ask for, printed beside the
        // holder. Empty by default — most tickets carry no condition.
        'entryConditions' => [],
        'banner' => null,
        'doorCode' => 'ABCD-1234',
        'qr' => 'data:image/svg+xml;base64,',
        'operatorLegalName' => 'Konventix Dev Operator',
        'brandName' => 'SXLan',
        'admissionId' => (string) Str::ulid(),
        'watermarkHtml' => '<div class="brandmark">brand mark</div>',
        'testSystemHtml' => '<div class="testsystem">TESTSYSTEM</div>',
    ], $overrides);
}

/**
 * `admission::tickets.document`'s `$pages` are pre-rendered HTML strings,
 * one per page (M7, #338) — `TicketDocumentRenderer` renders each one
 * itself, inside that page's own `Locales::within()`, so the template never
 * opens a locale window or sees raw page data. A test pinning the document
 * markup (watermark order, banner styling) without going through the
 * renderer and dompdf renders `ticketPageFixture()` through the page view
 * first, exactly as the renderer does, then hands that string to the
 * document view.
 */
function ticketDocumentHtml(array $overrides = [], bool $first = true): string
{
    $renderedPage = view('admission::tickets.page', ['page' => ticketPageFixture($overrides), 'first' => $first])->render();

    return view('admission::tickets.document', ['pages' => [$renderedPage]])->render();
}

/**
 * A user holding one Admission capability on the brand, granted the way
 * `permissions:sync` materialises it — a brand role plus a `model_has_roles`
 * row — which is the shape `PermissionHolders` reads (#292). Mirrors
 * Resources' `seatingUserWithBookOnBehalf()`.
 */
function admissionUserWithPermission(string $brandId, string $permission): User
{
    $user = User::factory()->create();

    PermissionModel::query()->firstOrCreate(['name' => $permission, 'guard_name' => 'web']);

    $role = Role::query()->create([
        'name' => 'Desk '.Str::lower(Str::random(4)),
        'guard_name' => 'web',
        'brand_id' => $brandId,
    ]);
    $role->givePermissionTo([$permission]);

    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
        'brand_id' => $brandId,
    ]);

    return $user;
}

/**
 * One enrolled door: a checkpoint on an event, a device holding a plain
 * bearer token, and the event's id (ADR-0033). Prefixed and here rather than
 * in a test file because two files call it (.ai/rules/tests.md).
 *
 * @return array{device: EntranceDevice, checkpoint: Checkpoint, token: string, eventId: string}
 */
function entranceTestLane(?string $eventId = null): array
{
    $eventId ??= (string) Str::ulid();

    $checkpoint = Checkpoint::factory()->forEvent($eventId)->create();
    $plain = Str::random(48);
    $device = EntranceDevice::factory()
        ->withToken($plain)
        ->create(['checkpoint_id' => $checkpoint->id]);

    return ['device' => $device, 'checkpoint' => $checkpoint, 'token' => $plain, 'eventId' => $eventId];
}

function entranceTestHeaders(string $plainToken): array
{
    return ['Authorization' => 'Bearer '.$plainToken, 'Accept' => 'application/json'];
}

/**
 * One accepted scan for `$admission`, shaped the way `RecordScan` emits it
 * (design §4.2): `AdmissionCheckedIn` carries no day or checkpoint here
 * because the presence projection reads neither — it resolves the day from
 * `EntranceEventProfile` by the scan instant. Shared by the presence
 * projection, hub-access and sweep tests (.ai/rules/tests.md), so it lives
 * here and not in any one of them.
 */
function presenceScan(Admission $admission, string $direction = 'in', string $at = '2026-10-16T20:00:00+02:00'): AdmissionCheckedIn
{
    return new AdmissionCheckedIn(
        checkInId: (string) Str::ulid(),
        admissionId: $admission->id,
        registrationId: $admission->registration_id ?? (string) Str::ulid(),
        eventId: $admission->event_id,
        brandId: $admission->brand_id,
        eventDayId: null,
        checkpointId: null,
        direction: $direction,
        scannedAt: $at,
    );
}

/**
 * A console account on the brand's operator host for the attendee list
 * (#329), holding the given capabilities on an operator-scoped role — the
 * admin host resolves permissions against the operator's team (ADR-0029).
 * The operator is the brand's own unless another is passed; `$host` must be
 * distinct per operator (`operators.admin_host` is unique). Every brand-owned
 * row a test needs must exist before its first admin-host request
 * (.ai/rules/tests.md).
 *
 * @param  list<string>  $permissions
 * @return array{0: Operator, 1: User}
 */
function attendeeConsoleOperator(
    Brand $brand,
    array $permissions = ['platform.access-admin', 'admission.check-in-attendees'],
    ?Operator $operator = null,
    string $host = 'admin.attendees.test',
): array {
    $operator ??= Operator::query()->findOrFail($brand->operator_id);
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $previousTeam = $registrar->getPermissionsTeamId();
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Attendee desk '.Str::lower(Str::random(4)),
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId($previousTeam);
    $registrar->forgetCachedPermissions();

    return [$operator, $admin];
}

/**
 * An event the attendee list can show (#329): Admission's event summary and
 * an entrance profile with one calendar day, 2026-10-16, so a test frozen on
 * that date reads "in" on that day (`Support\LatestAcceptedCheckIn`).
 *
 * @return array{eventId: string, dayId: string}
 */
function attendeeFixture(Brand $brand, string $name = 'Kon Fest 2026'): array
{
    $eventId = (string) Str::ulid();
    $dayId = (string) Str::ulid();

    ticketEventSummary($brand, $eventId, ['name' => $name]);
    EntranceEventProfile::factory()
        ->policy(ReentryPolicy::Unlimited)
        ->withDays([['day_id' => $dayId, 'date' => '2026-10-16', 'sequence' => 1, 'label' => 'Freitag']])
        ->create(['event_id' => $eventId]);

    return ['eventId' => $eventId, 'dayId' => $dayId];
}

/**
 * One ticket of the event, with an optional holder and buyer, and — when
 * `$typeName` is given — Admission's registration summary for it, written
 * the way `ProjectRegistrationSummary` would (the brand explicitly, never
 * mass-assigned).
 */
function attendeeTicket(
    Brand $brand,
    string $eventId,
    ?Person $holder = null,
    ?Person $buyer = null,
    ?string $typeName = null,
    string $status = 'confirmed',
    array $overrides = [],
): Admission {
    $admission = Admission::factory()->create(array_merge([
        'event_id' => $eventId,
        'holder_user_id' => $holder?->id,
        'buyer_user_id' => $buyer?->id,
    ], $overrides));

    if ($typeName !== null && $admission->registration_id !== null) {
        (new RegistrationSummary(['registration_id' => $admission->registration_id, 'type_name' => $typeName, 'status' => $status]))
            ->forceFill(['brand_id' => $brand->id])
            ->save();
    }

    return $admission;
}

/**
 * A console ticket URL on the operator's admin host (#329): the ticket page,
 * or with `$action` (`check-in`, `check-out`) one of its two writes. The
 * host goes in the URL (.ai/rules/tests.md).
 */
function attendeeTicketUrl(Operator $operator, string $admissionId, ?string $action = null): string
{
    $url = "http://{$operator->admin_host}/admin/tickets/{$admissionId}";

    return $action === null ? $url : "{$url}/{$action}";
}

/**
 * A console account for the Einlass page (entrance PWA design §4): holds the
 * given capabilities on an operator-scoped role, on the host
 * `admin.entrance.test` unless another is passed. A thin wrapper over
 * `attendeeConsoleOperator()` with the slice's usual capability set.
 *
 * @param  list<string>  $capabilities
 * @return array{0: Operator, 1: User}
 */
function entranceConsole(
    Brand $brand,
    array $capabilities = ['platform.access-admin', 'admission.manage-checkpoints'],
    ?Operator $operator = null,
    string $host = 'admin.entrance.test',
): array {
    return attendeeConsoleOperator($brand, $capabilities, $operator, $host);
}

/**
 * A URL of the Einlass page on the operator's admin host: the page itself, or
 * with `$tab` one of its tab slugs (`devices`, `checkpoints`, …) or a path
 * below one. The host goes in the URL (.ai/rules/tests.md).
 */
function entranceConsoleUrl(Operator $operator, string $eventId, string $tab = ''): string
{
    $url = "http://{$operator->admin_host}/admin/events/{$eventId}/entrance";

    return $tab === '' ? $url : "{$url}/{$tab}";
}

/**
 * An assigned ticket for the door-search tests: a holder with the given
 * display name (and handle) projected as `admission_people`, plus any
 * admission overrides (`id` is honoured — factories are unguarded).
 */
function entranceSearchTicket(string $eventId, string $displayName, ?string $username = null, array $overrides = []): Admission
{
    $person = ticketPerson([
        'display_name' => $displayName,
        'username' => $username ?? Str::slug($displayName).'-'.strtolower(Str::random(4)),
    ]);

    return Admission::factory()->assigned($person->id)->create(array_merge(['event_id' => $eventId], $overrides));
}

/**
 * Moves an admission to another brand without going through BelongsToBrand's
 * creating hook (which stamps the ambient brand).
 */
function entranceSearchMoveToBrand(Admission $admission, Brand $brand): void
{
    DB::table('admissions')->where('id', $admission->id)->update(['brand_id' => $brand->id]);
}

/**
 * @param  list<EntranceSearchResultData>  $results
 * @return list<string>
 */
function entranceSearchIds(array $results): array
{
    return array_map(static fn ($result): string => $result->admissionId, $results);
}

/**
 * A check-in row as a device would have written it, without going through the
 * core (the tests below pin timing, so the instant is the caller's). The
 * checkpoint and device come from an `entranceTestLane()`.
 *
 * @param  array{device: EntranceDevice, checkpoint: Checkpoint, token: string, eventId: string}  $lane
 * @param  array<string, mixed>  $overrides
 */
function cancelTestCheckIn(array $lane, Admission $admission, string $at, string $direction = 'in', array $overrides = []): CheckIn
{
    return CheckIn::factory()->create(array_merge([
        'admission_id' => $admission->id,
        'registration_id' => $admission->registration_id,
        'checkpoint_id' => $lane['checkpoint']->id,
        'device_id' => $lane['device']->id,
        'direction' => $direction,
        'scanned_at' => CarbonImmutable::parse($at)->utc(),
        'client_scan_id' => (string) Str::uuid(),
    ], $overrides));
}

/**
 * One item of a cancellation batch for `$checkIn`.
 *
 * @param  array<string, mixed>  $extra
 * @return array{client_cancel_id: string, client_scan_id: string, requested_at: string, operator_user_id?: ?string, operator_label?: ?string}
 */
function cancelTestItem(CheckIn $checkIn, string $requestedAt, array $extra = []): array
{
    return array_merge([
        'client_cancel_id' => (string) Str::uuid(),
        'client_scan_id' => $checkIn->client_scan_id,
        'requested_at' => $requestedAt,
    ], $extra);
}

/**
 * Puts a place under a ticket's seat (`$admissionId` set) or on its registration
 * without a binding (null) by emitting what Resources would, so the projections
 * fill the way they do live (#103). The category is named by `$typeId`/`$typeName`.
 */
function attendeeSeatBook(Brand $brand, string $eventId, string $registrationId, ?string $admissionId, string $ref, string $typeId, string $typeName, ?string $seatRowId = null, ?string $seatRowLabel = null): void
{
    event(new ResourceBookingConfirmed(
        bookingId: (string) Str::ulid(),
        resourceId: (string) Str::ulid(),
        brandId: $brand->id,
        holderType: 'registration',
        holderId: $registrationId,
        registrationId: $registrationId,
        quantity: 1,
        startsAt: now()->toIso8601String(),
        endsAt: now()->addDay()->toIso8601String(),
        confirmedAt: now()->toIso8601String(),
        eventId: $eventId,
        resourceTypeId: $typeId,
        claimId: (string) Str::ulid(),
        label: 'Seat '.$ref,
        ref: $ref,
        admissionId: $admissionId,
        resourceTypeName: $typeName,
        seatRowId: $seatRowId,
        seatRowLabel: $seatRowLabel,
    ));
}

/** The attendee list (or, with `$path`, its print view or export) on the operator's admin host. */
function attendeeListUrl(Operator $operator, string $eventId, array $query = [], string $path = ''): string
{
    $url = "http://{$operator->admin_host}/admin/events/{$eventId}/attendees".$path;

    return $query === [] ? $url : $url.'?'.http_build_query($query);
}

/**
 * Four tickets: `a` bound to A-10 (Premium), `b` bound to A-2 (Premium), `c`
 * without its own seat but its registration holds B-1 unbound (Standard),
 * `d` seatless. `a` and `b` are "Weekend Pass", `c` "Day Ticket", `d` "Day Ticket".
 *
 * @return array{a: Admission, b: Admission, c: Admission, d: Admission, premium: string, standard: string}
 */
function attendeeSeatScene(Brand $brand, string $eventId): array
{
    $premium = (string) Str::ulid();
    $standard = (string) Str::ulid();

    $a = attendeeTicket($brand, $eventId, holder: ticketPerson(['display_name' => 'Anna']), typeName: 'Weekend Pass');
    $b = attendeeTicket($brand, $eventId, holder: ticketPerson(['display_name' => 'Berta']), typeName: 'Weekend Pass');
    $c = attendeeTicket($brand, $eventId, holder: ticketPerson(['display_name' => 'Carla']), typeName: 'Day Ticket');
    $d = attendeeTicket($brand, $eventId, holder: ticketPerson(['display_name' => 'Dora']), typeName: 'Day Ticket');

    attendeeSeatBook($brand, $eventId, (string) $a->registration_id, $a->id, 'A-10', $premium, 'Premium');
    attendeeSeatBook($brand, $eventId, (string) $b->registration_id, $b->id, 'A-2', $premium, 'Premium');
    attendeeSeatBook($brand, $eventId, (string) $c->registration_id, null, 'B-1', $standard, 'Standard');

    return compact('a', 'b', 'c', 'd', 'premium', 'standard');
}

/** @param  array<string, string>  $query */
function attendeeSeatIds(object $test, Operator $operator, User $admin, string $eventId, array $query): array
{
    $ids = [];

    $test->actingAs($admin)
        ->get(attendeeListUrl($operator, $eventId, $query))
        ->assertOk()
        ->assertInertia(function (Assert $page) use (&$ids): void {
            $ids = collect($page->toArray()['props']['attendees']['data'])->pluck('admissionId')->all();
        });
    app()->forgetScopedInstances();

    return $ids;
}

/**
 * ADR-0015 denial for an Admission Action (step 2 of 0.28.0): a signed-in
 * person who holds nothing is refused by the dispatcher, the refusal is
 * audited as `authorization.denied` carrying the Action's class and
 * capability, and a WARNING `authorization.denied` log record is written.
 * The caller asserts "nothing was written" itself.
 *
 * For an Action that declares `Capability::Authenticated` the refusal comes
 * from its row rule (the buyer, the claimant, `SystemOnly`), so the caller
 * passes arguments the fresh person does not own.
 */
function admissionAssertDenied(string $action, mixed ...$arguments): void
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
 * What the console middleware does for a request, for tests that dispatch
 * without going through HTTP (staffingConsoleSignIn's copy): the operator's
 * team for the permission lookup, the person signed in, the console scope
 * resolved (pass `$resolveScope: false` for a request that never resolved
 * one).
 */
function admissionConsoleSignIn(Operator $operator, User $user, bool $resolveScope = true): void
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();

    test()->actingAs($user->fresh());

    if ($resolveScope) {
        app(ConsoleScope::class)->resolve($operator, $user);
    }
}

/**
 * The door search as `EntranceSearchController` runs it (addendum R6, R12):
 * the device's Query dispatched as the entrance-device actor, then the
 * mapper — what the door search Action answered before Task 9 split it, so
 * the door search tests keep their assertions.
 *
 * @return list<EntranceSearchResultData>
 */
function entranceSearchFor(EntranceDevice $device, string $term): array
{
    $admissions = app(ActionDispatcher::class)
        ->as(Actor::system(EnsureEntranceDevice::ACTOR))
        ->query(EntranceAdmissionSearchQuery::class, $device, $term)
        ->get();

    return app(EntranceSearchResults::class)->of($admissions);
}

/**
 * A label station (#655) for the brand, its plaintext token, and one admission
 * of the same event held by a person with a username and two social handles.
 * Tests for the station API and for the job routing share it.
 *
 * @return array{station: LabelStation, token: string, eventId: string, admission: Admission, person: Person}
 */
function labelStationScene(Brand $brand, array $stationAttributes = [], array $admissionAttributes = []): array
{
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId, ['name' => 'SX31']);

    $plain = LabelStation::TOKEN_PREFIX.Str::random(48);
    $station = LabelStation::factory()->withToken($plain)->create(array_merge(['event_id' => $eventId], $stationAttributes));

    $person = ticketPerson([
        'display_name' => 'Max Mustermann',
        'username' => 'Frag0r',
        'social_links' => ['discord' => 'frag0r', 'steam' => 'fragsteam', 'x' => 'thirdone'],
    ]);
    $admission = ticketAdmissionFor($eventId, $person, $admissionAttributes);

    return ['station' => $station, 'token' => $plain, 'eventId' => $eventId, 'admission' => $admission, 'person' => $person];
}

/** @return array<string, string> */
function labelStationHeaders(string $plainToken): array
{
    return ['Authorization' => 'Bearer '.$plainToken, 'Accept' => 'application/json'];
}
