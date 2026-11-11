<?php

declare(strict_types=1);

use AltchaOrg\Altcha\Algorithm\Pbkdf2;
use AltchaOrg\Altcha\Altcha;
use AltchaOrg\Altcha\Challenge;
use AltchaOrg\Altcha\Payload;
use AltchaOrg\Altcha\SolveChallengeOptions;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Konventix\Admission\Events\ParticipantAdmitted;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Blocks\LimitsCacheTtl;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Captcha\AltchaChallenges;
use Konventix\Platform\Data\ActiveEventData;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\InteractionKind;
use Konventix\Platform\Hub\HubRegistry;
use Konventix\Platform\Interactions\LimitsInteractions;
use Konventix\Platform\Interactions\Subject;
use Konventix\Platform\Interactions\SubjectDescription;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Interactions\SubjectType;
use Konventix\Platform\Interactions\SubjectTypeRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\UserThemeChoice;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Observability\GaugeSnapshots;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Rooms\RoomSubjectDescription;
use Konventix\Platform\Rooms\RoomSubjectKind;
use Konventix\Platform\Rooms\RoomSubjectType;
use Konventix\Platform\Tests\Fixtures\Blocks\ProbeBlock;
use Konventix\Platform\Theming\CompileThemeStylesheet;
use Konventix\Platform\Theming\EnsureBrandTheme;
use Laravel\Pennant\Feature;
use Spatie\Permission\PermissionRegistrar;

/**
 * The instance's one operator (ADR-0001): the one `TestCase::setUp()`'s brand
 * and every `Brand::factory()` default already run under, else a fresh one.
 * A console helper that minted its own operator left `withBrand()` and
 * factory brands under a different one, which only worked while
 * `exists:brands,id` let the console write into another operator's brand
 * (#163, Task 6c).
 */
function instanceOperator(): Operator
{
    return Operator::query()->orderBy('created_at')->orderBy('id')->first() ?? Operator::factory()->create();
}

/**
 * Helpers that more than one file of this module's suite calls. Pest loads
 * every module's tests/Helpers.php from tests/Pest.php, so they exist in
 * every worker of a parallel run — a function declared inside a *Test.php
 * file exists only in the process that happened to load that file, and the
 * names stay process-global across all modules (.ai/rules/tests.md).
 */
function operatorWithAdmin(): array
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.op.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach (['platform.access-admin', 'platform.view-brands', 'platform.manage-brands'] as $name) {
        PermissionModel::query()->firstOrCreate([
            'name' => $name,
            'guard_name' => 'web',
        ]);
    }

    $role = Role::query()->create([
        'name' => 'Operator Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo(PermissionModel::query()->pluck('name')->all());

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

/**
 * The theme editor's operator (ThemeAdminTest, ThemeImportExportTest):
 * mirrors operatorWithAdmin() under its own admin host and brand, and
 * grants exactly the capabilities each test names so a 403 test proves
 * platform.access-admin alone is not enough.
 *
 * @param  array<int, string>  $capabilities
 * @return array{0: Operator, 1: User, 2: Brand}
 */
function operatorWithThemeAdmin(array $capabilities = ['platform.access-admin', 'platform.manage-brand-theme']): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.theme.test'])->save();

    $brand = Brand::factory()->withDomain('theme-brand.test')->create();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($capabilities as $name) {
        PermissionModel::query()->firstOrCreate([
            'name' => $name,
            'guard_name' => 'web',
        ]);
    }

    $role = Role::query()->create([
        'name' => 'Theme Tester',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($capabilities);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin, $brand];
}

/**
 * A console user holding ONE brand-scoped role with `$capabilities` on
 * `$brand` (#163 option A). Pass `$user` to add a second brand's role to the
 * same account. The team id is restored afterwards so the caller's own
 * scope is untouched.
 *
 * @param  list<string>  $capabilities
 */
function brandConsoleUser(Brand $brand, array $capabilities = ['platform.access-admin'], ?User $user = null): User
{
    $registrar = app(PermissionRegistrar::class);
    $previousTeam = $registrar->getPermissionsTeamId();
    $registrar->setPermissionsTeamId($brand->getKey());

    foreach ($capabilities as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Brand console '.Str::lower(Str::random(6)),
        'guard_name' => 'web',
        'brand_id' => $brand->getKey(),
    ]);
    $role->givePermissionTo($capabilities);

    $user ??= User::factory()->create();
    $user->assignRole($role);
    $user->unsetRelation('roles');

    $registrar->setPermissionsTeamId($previousTeam);
    $registrar->forgetCachedPermissions();

    return $user;
}

/**
 * The Admission event that opens the live hub for a person (design §5.1):
 * what `ActiveEventContextTest` and `ActiveEventSharedPropTest` feed the
 * `platform_hub_access` projection with. Display fields are fixed so the
 * assertions have something to compare; only the ids and the instant vary.
 *
 * `$admissionId` defaults to an invented ULID, which is all a test about
 * the *context* needs. A test that renders the hub against the real
 * registry passes a real admission's id instead: since D-HUB-05 the
 * `admission.my-ticket-link` link looks that admission up, and an id
 * nobody issued withdraws the link (`HubLink`) rather than offering it.
 */
function hubAdmitted(string $brandId, string $userId, string $eventId, string $admittedAt = '2026-10-16T18:00:00Z', ?string $admissionId = null): ParticipantAdmitted
{
    return new ParticipantAdmitted(
        userId: $userId,
        eventId: $eventId,
        brandId: $brandId,
        admissionId: $admissionId ?? (string) Str::ulid(),
        admittedAt: $admittedAt,
        windowEndsAt: null,
        dayLabel: 'Freitag',
        eventName: 'Kon Fest',
        eventSlug: 'kon-fest',
    );
}

/**
 * The `ActiveEventData` a hub card's payload closure is handed (design
 * §5.2), built directly instead of through `ActiveEventContext`: a card
 * test is about what the *card* makes of the running event, not about how
 * that event was resolved — `ActiveEventContextTest` already owns the
 * resolution. Display fields are fixed so an assertion has something to
 * compare; only the ids vary.
 *
 * Here rather than in a test file because Admission's and Content's card
 * tests both call it, and a function declared in a *Test.php exists only
 * in the worker that loaded it (.ai/rules/tests.md).
 *
 * `$brand` and `$user` name the pair the hub was resolved for — neither is
 * a field of `ActiveEventData`, they are in the signature so the call site
 * reads like the real one does.
 */
function hubActiveEventFor(Brand $brand, User $user, string $eventId, string $admissionId): ActiveEventData
{
    return new ActiveEventData(
        eventId: $eventId,
        eventSlug: 'kon-fest',
        eventName: 'Kon Fest',
        admissionId: $admissionId,
        dayLabel: 'Freitag',
        admittedAt: '2026-10-16T18:00:00+00:00',
        windowEndsAt: null,
        onSite: true,
    );
}

/**
 * An empty `HubRegistry`, bound in place of the application's for the rest
 * of the test.
 *
 * `HubPageTest` and `HubReplacesHomeTest` are about the *page* — the
 * operator's order, the payload a hidden card never runs, which component
 * `/` renders — not about what any module happens to contribute. Since
 * D-HUB-05 four modules register real cards and links at boot, and one of
 * them resolves the member's actual admission: a synthetic `hubAdmitted()`
 * row names an admission that was never issued, and rendering every
 * registered card against it says nothing about the page.
 *
 * So those tests render against a registry they own and fill themselves.
 * What the four launch contributions register is `HubLaunchContributionsTest`'s
 * subject, and what each one builds is its own module's.
 */
function hubIsolatedRegistry(): HubRegistry
{
    $registry = new HubRegistry(app(ModuleGate::class));

    app()->instance(HubRegistry::class, $registry);

    return $registry;
}

/**
 * A catalogue theme with its stylesheet compiled (ADR-0074) — on the faked
 * media disk the calling test set up.
 */
function themeCompiledCatalogue(string $name): Theme
{
    return app(CompileThemeStylesheet::class)->handle(Theme::factory()->create(['name' => $name]));
}

/**
 * A brand with its brand theme and the given catalogue themes offered, all
 * compiled (ADR-0074) — on the faked media disk the calling test set up.
 * BrandThemeSettingsTest and ThemeChoiceTest both use it.
 *
 * @return array{0: Theme, 1: list<Theme>} the brand theme and the offered themes
 */
function themeBrandOffering(Brand $brand, string ...$catalogueNames): array
{
    $own = app(EnsureBrandTheme::class)->handle($brand);

    $offered = array_values(array_map(
        fn (string $name): Theme => themeCompiledCatalogue($name),
        $catalogueNames,
    ));

    $brand->forceFill(['offered_theme_ids' => array_map(fn (Theme $theme): string => (string) $theme->getKey(), $offered)])->save();

    return [$own, $offered];
}

/**
 * A member's stored theme choice for a brand, written directly.
 */
function themeChoiceFor(Brand $brand, string $userId, Theme $theme, int $generation = 1): UserThemeChoice
{
    $choice = new UserThemeChoice(['user_id' => $userId, 'theme_id' => $theme->getKey(), 'generation' => $generation]);
    $choice->brand_id = (string) $brand->getKey();
    $choice->save();

    return $choice;
}

/**
 * A subject type for Platform's own tests: module `fixture`, type `thing`.
 * `$visible`/`$writable` are id lists; `$mode` applies to every id. Removal
 * is recorded in `$removed`.
 *
 * @param  list<string>  $visible
 * @param  list<string>  $writable
 * @param  list<InteractionKind>|null  $allows
 */
function interactionsFakeSubjectType(array $visible, array $writable = [], CommentMode $mode = CommentMode::Open, ?array $allows = null, string $module = 'fixture', string $type = 'thing'): SubjectType
{
    return new class($visible, $writable, $mode, $allows, $module, $type) implements LimitsInteractions, SubjectType
    {
        /** @var list<string> */
        public array $removed = [];

        /**
         * @param  list<string>  $visible
         * @param  list<string>  $writable
         * @param  list<InteractionKind>|null  $allows
         */
        public function __construct(private array $visible, private array $writable, private CommentMode $mode, private ?array $allows, private string $moduleName, private string $typeName) {}

        public function module(): string
        {
            return $this->moduleName;
        }

        public function type(): string
        {
            return $this->typeName;
        }

        public function exists(string $id): bool
        {
            return in_array($id, $this->visible, true) || in_array($id, $this->writable, true);
        }

        public function canView(?Authenticatable $user, string $id): bool
        {
            return in_array($id, $this->visible, true);
        }

        public function canInteract(Authenticatable $user, string $id): bool
        {
            return in_array($id, $this->writable, true);
        }

        public function commentMode(string $id): CommentMode
        {
            return $this->mode;
        }

        public function describe(string $id): SubjectDescription
        {
            return new SubjectDescription('Thing '.$id, '/things/'.$id, null, null, true);
        }

        public function removeSubject(string $id, string $reason, ?string $moderatorUserId): void
        {
            $this->removed[] = $id;
        }

        public function allows(InteractionKind $kind): bool
        {
            return $this->allows === null || in_array($kind, $this->allows, true);
        }
    };
}

/**
 * A resolved fixture subject anyone may see and write, under a type key of
 * its own so one test can hold several with different comment modes.
 */
function interactionsSubject(string $id, CommentMode $mode = CommentMode::Open): Subject
{
    $type = 'thing-'.Str::lower(Str::random(8));
    app(SubjectTypeRegistry::class)->register(interactionsFakeSubjectType([$id], [$id], $mode, type: $type));

    return app(Subjects::class)->resolve('fixture', $type, $id, null);
}

/**
 * The operator owning `$brand`, an admin host, and a console user holding
 * `$permissions` under the operator team — the moderation queue's tests.
 *
 * @param  list<string>  $permissions
 * @return array{0: Operator, 1: User}
 */
function interactionsConsole(Brand $brand, array $permissions = ['platform.access-admin', 'platform.moderate-interactions'], string $host = 'admin.interactions.test'): array
{
    $operator = Operator::query()->findOrFail($brand->operator_id);
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Moderation '.Str::lower(Str::random(6)), 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);

    $user = User::factory()->create();
    $user->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $user];
}

/**
 * A real JPEG of `$width` × `$height` with an EXIF block carrying an
 * orientation, a capture time and a GPS latitude — built by hand so no tool
 * is needed: GD writes the pixels, the APP1 segment (little-endian TIFF:
 * IFD0 → Exif IFD with DateTimeOriginal, → GPS IFD with GPSLatitudeRef and
 * GPSLatitude) goes right after SOI.
 */
function platformJpegWithExif(int $width, int $height, string $capturedAt = '2026:07:18 21:15:03', int $orientation = 1): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, intdiv($width, 2), $height, (int) imagecolorallocate($image, 200, 30, 30));
    ob_start();
    imagejpeg($image, null, 90);
    $jpeg = (string) ob_get_clean();
    imagedestroy($image);

    $ifd0 = pack('v', 3)
        .pack('vvV', 0x0112, 3, 1).pack('vv', $orientation, 0)
        .pack('vvVV', 0x8769, 4, 1, 50)
        .pack('vvVV', 0x8825, 4, 1, 88)
        .pack('V', 0);
    $exifIfd = pack('v', 1).pack('vvVV', 0x9003, 2, 20, 68).pack('V', 0);
    $date = substr(str_pad($capturedAt, 19), 0, 19)."\0";
    $gpsIfd = pack('v', 2)
        .pack('vvV', 0x0001, 2, 2)."N\0\0\0"
        .pack('vvVV', 0x0002, 5, 3, 118)
        .pack('V', 0);
    $latitude = pack('VVVVVV', 52, 1, 31, 1, 0, 1);
    $tiff = 'II'.pack('v', 42).pack('V', 8).$ifd0.$exifIfd.$date.$gpsIfd.$latitude;
    $payload = "Exif\0\0".$tiff;

    return "\xFF\xD8\xFF\xE1".pack('n', 2 + strlen($payload)).$payload.substr($jpeg, 2);
}

/**
 * A room subject type for tests (ADR-0078): `$subjects` exist; `$rules` maps
 * `read`, `write`, `moderate` to user ids and `roles` to `user id => role`.
 * `ArrayObject` so a test can take access away mid-test — the "lost access"
 * cases — without registering a second type for the same kind. Lives here
 * because Platform's and Community's tests both call it (.ai/rules/tests.md).
 *
 * @param  list<string>  $subjects
 * @param  ArrayObject<string, mixed>  $rules
 */
function roomsFakeSubjectType(
    RoomSubjectKind $kind,
    string $module,
    array $subjects,
    ArrayObject $rules,
    ?string $brandId = null,
    ?string $eventId = null,
    int $retentionDays = 90,
): RoomSubjectType {
    return new class($kind, $module, $subjects, $rules, $brandId, $eventId, $retentionDays) implements RoomSubjectType
    {
        /**
         * @param  list<string>  $subjects
         * @param  ArrayObject<string, mixed>  $rules
         */
        public function __construct(
            private readonly RoomSubjectKind $kindValue,
            private readonly string $moduleName,
            private readonly array $subjects,
            private readonly ArrayObject $rules,
            private readonly ?string $brandId,
            private readonly ?string $eventId,
            private readonly int $retentionDays,
        ) {}

        public function module(): string
        {
            return $this->moduleName;
        }

        public function kind(): RoomSubjectKind
        {
            return $this->kindValue;
        }

        public function exists(string $subjectId): bool
        {
            return in_array($subjectId, $this->subjects, true);
        }

        public function describe(string $subjectId): RoomSubjectDescription
        {
            return new RoomSubjectDescription(
                brandId: $this->brandId ?? (string) app(BrandContext::class)->id(),
                eventId: $this->eventId,
                title: 'Fixture '.$this->kindValue->value,
                url: null,
                retentionDays: $this->retentionDays,
            );
        }

        public function brandOf(string $subjectId): ?string
        {
            return $this->exists($subjectId) ? ($this->brandId ?? (string) app(BrandContext::class)->id()) : null;
        }

        public function canRead(Authenticatable $user, string $subjectId): bool
        {
            return $this->listed('read', $user);
        }

        public function canWrite(Authenticatable $user, string $subjectId): bool
        {
            return $this->listed('write', $user);
        }

        public function canModerate(Authenticatable $user, string $subjectId): bool
        {
            return $this->listed('moderate', $user);
        }

        public function roleOf(Authenticatable $user, string $subjectId): ?string
        {
            $roles = $this->rules['roles'] ?? [];

            return is_array($roles) ? ($roles[(string) $user->getAuthIdentifier()] ?? null) : null;
        }

        public function rolesOf(array $users, string $subjectId): array
        {
            $roles = [];

            foreach ($users as $user) {
                $role = $this->roleOf($user, $subjectId);

                if ($role !== null) {
                    $roles[(string) $user->getAuthIdentifier()] = $role;
                }
            }

            return $roles;
        }

        private function listed(string $rule, Authenticatable $user): bool
        {
            $ids = $this->rules[$rule] ?? [];

            return is_array($ids) && in_array((string) $user->getAuthIdentifier(), $ids, true);
        }
    };
}

/**
 * The SQL one request runs, as a fresh worker would serve it: scoped
 * instances forgotten and Pennant's memo flushed, which is the boundary FPM
 * and Octane give (.ai/rules/tests.md, Octane's PennantServiceProvider). For
 * the 0.24.0 query budgets (spec §7) — call it once to warm the per-brand
 * cache, then again to measure. Here because five modules' budget tests
 * call it.
 *
 * @param  Closure(): mixed  $request
 * @return list<string>
 */
function queryBudgetQueries(Closure $request): array
{
    app()->forgetScopedInstances();
    Feature::flushCache();
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $request();
    } finally {
        DB::disableQueryLog();
    }

    return array_map(fn (array $query): string => $query['query'], DB::getQueryLog());
}

/** Writes every module's gauge snapshot now, as `metrics:snapshot` does on the scheduler. */
function refreshGaugeSnapshots(): void
{
    app(GaugeSnapshots::class)->refreshAll();
}

/**
 * A console user of the instance's operator on `$host` (console dashboards,
 * #503), holding `platform.access-admin` plus `$permissions` on the
 * operator team. The instance operator, so the test brand and every factory
 * brand are this operator's. A second call with the same host adds another
 * user to the same operator (`admin_host` is unique, .ai/rules/tests.md).
 *
 * @param  list<string>  $permissions
 * @return array{0: Operator, 1: User}
 */
function dashboardConsoleOperator(array $permissions, string $host): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $previousTeam = $registrar->getPermissionsTeamId();
    $registrar->setPermissionsTeamId($operator->getKey());

    $granted = ['platform.access-admin', ...$permissions];

    foreach ($granted as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Dashboard '.Str::lower(Str::random(6)),
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($granted);

    $user = User::factory()->create();
    $user->assignRole($role);

    $registrar->setPermissionsTeamId($previousTeam);
    $registrar->forgetCachedPermissions();

    return [$operator, $user];
}

/**
 * The dashboard's deferred attention list the way the page loads it after
 * mount (#503): the full GET (for the asset version), then the partial
 * reload of `attention` — with the request boundary Octane gives between
 * them (`forgetScopedInstances`, .ai/rules/tests.md).
 *
 * @param  array<string, mixed>  $session
 * @return list<array<string, mixed>>
 */
function dashboardAttentionFor(User $user, string $host, array $session = []): array
{
    $page = test()->actingAs($user)->withSession($session)
        ->get("http://{$host}/admin")
        ->assertOk()
        ->viewData('page');
    app()->forgetScopedInstances();

    $items = test()->actingAs($user)->withSession($session)
        ->get("http://{$host}/admin", [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) ($page['version'] ?? ''),
            'X-Inertia-Partial-Component' => 'admin/Dashboard',
            'X-Inertia-Partial-Data' => 'attention',
        ])
        ->assertOk()
        ->json('props.attention');
    app()->forgetScopedInstances();

    return $items;
}

/**
 * One dashboard card endpoint's JSON answer (#503), followed by the
 * request boundary, so the next call in the same test resolves its scope,
 * selection and cache versions afresh.
 *
 * @param  array<string, mixed>  $session
 */
function dashboardCardResponse(User $user, string $url, array $session = []): TestResponse
{
    $response = test()->actingAs($user)->withSession($session)->getJson($url);
    app()->forgetScopedInstances();

    return $response;
}

/**
 * Dispatches `$action` as a signed-in person who holds no capability and
 * asserts the whole refusal (ADR-0015 "Denials"): `AuthorizationDenied`, the
 * audited `authorization.denied` row carrying the Action's class and
 * capability with the person as actor, and the WARNING log record. For a
 * participant Action (`platform.authenticated`) the person passes the
 * capability and is refused by the row rule: the same three records.
 */
function platformAssertDenied(string $action, mixed ...$arguments): void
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
 * without HTTP: the permission team (the operator's, or the active brand's
 * for a brand user), the person signed in, the console scope resolved and,
 * for a brand user, activated on `$activeBrandId`. Prefixed with the module:
 * Pest helpers are process-global (.ai/rules/tests.md).
 */
function platformConsoleSignIn(Operator $operator, User $user, ?string $activeBrandId = null): void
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
 * Registers a block type for the renderer tests (D-PLT-15) and returns it, so
 * a test can count how often it was resolved. `$limit` makes it limit its
 * freshness to that many seconds (`LimitsCacheTtl`).
 */
function blockCacheProbe(string $key, bool $viewerIndependent, ?int $limit = null): ProbeBlock
{
    $probe = match (true) {
        $viewerIndependent && $limit !== null => new class extends ProbeBlock implements LimitsCacheTtl, ViewerIndependent
        {
            public function cacheTtlFor(array $data, int $maxSeconds): int
            {
                return min($maxSeconds, (int) $this->limit);
            }
        },
        $viewerIndependent => new class extends ProbeBlock implements ViewerIndependent {},
        $limit !== null => new class extends ProbeBlock implements LimitsCacheTtl
        {
            public function cacheTtlFor(array $data, int $maxSeconds): int
            {
                return min($maxSeconds, (int) $this->limit);
            }
        },
        default => new class extends ProbeBlock {},
    };

    $probe->probeKey = $key;
    $probe->limit = $limit;
    app(BlockRegistry::class)->register($probe);

    return $probe;
}

/**
 * A query string as the JSON body of the console search palette's POST
 * (`/admin/search/results`): the term travels in the body so the proxy's
 * access log never sees it (#677). `q[]=x` stays an array.
 *
 * @return array<string, mixed>
 */
function searchRequestBody(string $query): array
{
    parse_str($query, $body);

    return $body;
}

/**
 * A solved ALTCHA payload as the widget would post it (#770): issues a
 * challenge for `$purpose` through the real endpoint logic and solves it with
 * the library's own solver, at the cost the test config sets. `$tamper` may
 * rewrite the decoded payload before it is encoded again.
 */
function altchaPayload(string $purpose = 'signup', ?Closure $tamper = null): string
{
    config(['altcha.cost' => 10, 'altcha.max_number' => 40]);

    $challenge = Challenge::fromArray(
        app(AltchaChallenges::class)->issue($purpose),
    );
    $solution = (new Altcha)->solveChallenge(new SolveChallengeOptions(
        algorithm: new Pbkdf2,
        challenge: $challenge,
    ));

    expect($solution)->not->toBeNull();

    $payload = (new Payload($challenge, $solution))->toArray();

    if ($tamper !== null) {
        $payload = $tamper($payload);
    }

    return base64_encode((string) json_encode($payload, JSON_UNESCAPED_SLASHES));
}
