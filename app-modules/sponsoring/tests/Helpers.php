<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Competition\Events\CompetitionAnnounced;
use Konventix\Competition\Events\CompetitionCreated;
use Konventix\Event\Events\EventCreated;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Media\StoreMediaUpload;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Sponsoring\Actions\CreateSponsor;
use Konventix\Sponsoring\Data\SponsorInput;
use Konventix\Sponsoring\Enums\Permission as SponsoringPermission;
use Konventix\Sponsoring\Models\CompetitionSponsor;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\Sponsor;
use Spatie\Permission\PermissionRegistrar;

/*
 * Sponsoring's shared test helpers. Here rather than in a *Test.php because
 * more than one file calls them, and under `--parallel` a worker loads only
 * the test files it was handed (.ai/rules/tests.md). Prefixed: helper names
 * are process-global across every module's tests.
 */

/**
 * A real image in `$brand`'s media library, `$width` × `$height` pixels,
 * uploaded through Platform's own action so `MediaLibrary::dimensionsOf()`
 * has bytes to measure. The caller fakes the media disk first
 * (`Storage::fake('media')`).
 */
function sponsoringLogo(Brand $brand, int $width = 400, int $height = 200): string
{
    return (string) app(StoreMediaUpload::class)->handle(
        brandId: (string) $brand->getKey(),
        file: UploadedFile::fake()->image('sponsor-'.Str::lower(Str::random(6)).'.png', $width, $height),
        altText: null,
        uploadedByUserId: null,
    )->getKey();
}

/**
 * A valid sponsor form for `$logoMediaId`, with any field overridden.
 *
 * @param  array<string, mixed>  $overrides
 */
function sponsoringInput(string $logoMediaId, array $overrides = []): SponsorInput
{
    return SponsorInput::from([
        'name' => 'Hexatech',
        'url' => 'https://hexatech.example',
        'logoMediaId' => $logoMediaId,
        'logoDarkMediaId' => null,
        'description' => null,
        'active' => true,
        ...$overrides,
    ]);
}

/**
 * The operator that owns `$brand`, given an admin host and a user holding
 * the given capabilities on it, granted the way `permissions:sync`
 * materialises them — `staffingConsoleOperator()`'s shape, with every
 * Sponsoring capability as the default. The host is distinct from every
 * other module's: `operators.admin_host` is unique.
 *
 * @param  list<string>|null  $permissions
 * @return array{0: Operator, 1: User}
 */
function sponsoringConsoleOperator(Brand $brand, ?array $permissions = null, string $host = 'admin.sponsoring.test'): array
{
    $permissions ??= ['platform.access-admin', ...array_map(static fn (SponsoringPermission $case): string => $case->value, SponsoringPermission::cases())];

    $operator = Operator::query()->findOrFail($brand->operator_id);
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Sponsoring Admin',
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
 * An event of `$brand` as Sponsoring learns it: `EventCreated`, the way
 * Event announces one. Fri 20 Nov 2026 10:00 to Sun 22 Nov 18:00
 * Europe/Berlin — 09:00Z to 17:00Z, because CET is UTC+1 in November.
 * Pass `$eventId` to announce an Event row a test created with Event's
 * factory (the landing page needs one). Returns the event's ULID.
 */
function sponsoringEvent(Brand $brand, ?string $eventId = null, string $name = 'Kon Fest'): string
{
    $eventId ??= (string) Str::ulid();

    event(new EventCreated(
        eventId: $eventId,
        brandId: (string) $brand->getKey(),
        slug: Str::slug($name).'-'.Str::lower(Str::random(4)),
        name: $name,
        startsAt: '2026-11-20 10:00:00',
        endsAt: '2026-11-22 18:00:00',
        timezone: 'Europe/Berlin',
        predecessorEventId: null,
    ));

    return $eventId;
}

/**
 * The sponsor ids selected for `$eventId`, in display order.
 *
 * @return list<string>
 */
function sponsoringSelectionOf(string $eventId): array
{
    return EventSponsor::withoutBrandScope()->where('event_id', $eventId)->orderBy('position')->pluck('sponsor_id')->all();
}

/**
 * Dispatches `$action` as a signed-in person who holds no capability and
 * asserts the whole refusal (ADR-0015 "Denials"): `AuthorizationDenied`, and
 * an audited `authorization.denied` carrying the Action's class and
 * capability with the person as actor.
 */
function sponsoringAssertDenied(string $action, mixed ...$arguments): void
{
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
}

/**
 * A competition of `$brand` as Sponsoring learns it: `CompetitionCreated`
 * (always a draft), then — for any other status — the backfill's
 * `CompetitionAnnounced`, which only projections hear. Pass
 * `$competitionId` for a Competition row a test created with Competition's
 * factory. Returns the competition's ULID.
 */
function sponsoringCompetition(Brand $brand, string $eventId, string $name = 'Main Cup', string $status = 'published', ?string $competitionId = null): string
{
    $competitionId ??= (string) Str::ulid();

    event(new CompetitionCreated(
        competitionId: $competitionId,
        eventId: $eventId,
        disciplineId: (string) Str::ulid(),
        brandId: (string) $brand->getKey(),
        name: $name,
        slug: Str::slug($name),
        status: 'draft',
        at: now()->toIso8601String(),
    ));

    if ($status !== 'draft') {
        event(new CompetitionAnnounced(
            competitionId: $competitionId,
            eventId: $eventId,
            brandId: (string) $brand->getKey(),
            name: $name,
            slug: Str::slug($name),
            status: $status,
            startsAt: null,
            announced: true,
        ));
    }

    return $competitionId;
}

/**
 * A token API world for Sponsoring (#664): an operator with an API host and a
 * token holding `$permissions` (every Sponsoring capability by default), the
 * brand `sxlan` with the module on, and an event of it. Prefixed
 * `sponsoringApi`: Pest helpers are process-global (.ai/rules/tests.md). The
 * caller fakes the media disk first (`Storage::fake('media')`).
 *
 * @param  list<string>|null  $permissions
 * @return array{secret: string, brand: Brand, event: string}
 */
function sponsoringApiWorld(?array $permissions = null): array
{
    $permissions ??= array_map(static fn (SponsoringPermission $case): string => $case->value, SponsoringPermission::cases());
    [$operator, , $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);
    test()->activateModule('sponsoring', $brand);

    return ['secret' => $secret, 'brand' => $brand, 'event' => sponsoringEvent($brand)];
}

/**
 * A sponsor of the brand in the ambient context, with a landscape logo.
 *
 * @param  array<string, mixed>  $overrides
 */
function sponsoringApiSponsor(Brand $brand, string $name = 'Hexatech', array $overrides = []): Sponsor
{
    return app(CreateSponsor::class)->handle((string) $brand->getKey(), sponsoringInput(sponsoringLogo($brand), ['name' => $name, ...$overrides]));
}

/**
 * The `sponsoring.*` audit entries written so far, by action.
 *
 * @return list<string>
 */
function sponsoringApiAudited(): array
{
    return DB::table('audit_log_entries')->where('action', 'like', 'sponsoring.%')->orderBy('occurred_at')->orderBy('id')->pluck('action')->all();
}

/**
 * What a dry run or a refused call must leave untouched: every sponsor row,
 * selection row, logo usage and `sponsoring.*` audit entry, as one comparable
 * value.
 *
 * @return array<string, mixed>
 */
function sponsoringApiSnapshot(): array
{
    return [
        'sponsors' => Sponsor::withoutBrandScope()->orderBy('id')->get()->toArray(),
        'event' => EventSponsor::withoutBrandScope()->orderBy('id')->get()->toArray(),
        'competition' => CompetitionSponsor::withoutBrandScope()->orderBy('id')->get()->toArray(),
        'usages' => DB::table('media_usages')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        // A refused call is itself audited (`authorization.denied`); only our own entries count.
        'audit' => DB::table('audit_log_entries')->where('action', 'like', 'sponsoring.%')->count(),
    ];
}
