<?php

declare(strict_types=1);

use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\ConsoleOidcRoleMapping;
use Konventix\Identity\Models\User;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Actions\AssignRoleToUser;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Laravel\Socialite\Two\User as SocialiteUser;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| Identity test helpers
|--------------------------------------------------------------------------
|
| Loaded once per process from tests/Pest.php. Under `--parallel` each worker
| loads only the test files it was handed, so a helper that more than one
| file calls has to live here rather than in a `*Test.php` (.ai/rules/tests.md).
| Names are process-global across every module: keep the `identity` prefix.
|
*/

/**
 * Drive the Steam OpenID callback for `$steamId` as if Steam had answered,
 * with the assertion check stubbed to `is_valid:true`. Shared by
 * SocialLoginTest and PlaceholderEmailTest.
 */
function identityCallbackFrom(object $test, string $steamId, ?string $nonce = 'nonce-value')
{
    Socialite::driver('steam')->setHttpClient(new Client([
        'handler' => HandlerStack::create(
            new MockHandler([new Response(200, [], "ns:http://specs.openid.net/auth/2.0\nis_valid:true\n")])
        ),
    ]));

    $query = [
        'openid_ns' => 'http://specs.openid.net/auth/2.0',
        'openid_mode' => 'id_res',
        'openid_op_endpoint' => 'https://steamcommunity.com/openid/login',
        'openid_claimed_id' => 'https://steamcommunity.com/openid/id/'.$steamId,
        'openid_identity' => 'https://steamcommunity.com/openid/id/'.$steamId,
        'openid_return_to' => 'http://localhost/auth/steam/callback',
        'openid_response_nonce' => '2026-08-19T10:00:00Zabcdef',
        'openid_assoc_handle' => '1234567890',
        'openid_signed' => 'signed,op_endpoint,claimed_id,identity,return_to,response_nonce,assoc_handle',
        'openid_sig' => 'c2lnbmF0dXJl',
        'nonce' => $nonce,
    ];

    return $test->withSession(['identity.social.steam.nonce' => $nonce])
        ->get('http://localhost/auth/steam/callback?'.http_build_query($query));
}

/**
 * Steam proves who somebody is and tells us nothing else — no email, and
 * (without a Web API key) not even a name. So a signup that starts at Steam
 * still has to ask, and the account it produces has no password at all.
 * Shared by SocialSignupTest and SignupPolicyConsentTest.
 */
function identityPendingSteamSignup(array $overrides = []): array
{
    return array_merge([
        'provider' => 'steam',
        'providerUserId' => '76561198000000900',
        'nickname' => 'gaben',
        'avatarUrl' => null,
        'email' => null,
    ], $overrides);
}

/**
 * #285: dispatch `AccountsMerged` the way `MergeUserAccounts` does — with a
 * fresh `AccountMergeReport` bound for the dispatch — and hand the report
 * back. Every module's merge test calls this; user ids may be bare ULIDs.
 *
 * `$dryRun: true` only switches the report to dry-run mode (what a listener
 * skips, such as a cache forget). It does NOT roll anything back: the rows
 * move for real. A "preview changes nothing" proof uses
 * `MergeUserAccounts::preview()`, which wraps the dispatch in a transaction
 * it rolls back.
 */
function identityMergeDispatch(string $survivorId, string $mergedId, bool $dryRun = false): AccountMergeReport
{
    $report = new AccountMergeReport($dryRun);
    app()->instance(AccountMergeReport::class, $report);

    try {
        // As MergeUserAccounts does: work that waits for every listener runs last.
        $report->beginListeners();

        event(new AccountsMerged(
            survivingUserId: $survivorId,
            mergedUserId: $mergedId,
            performedByUserId: (string) Str::ulid(),
            mergedAt: now()->toIso8601String(),
        ));

        $report->finishListeners();
    } finally {
        app()->forgetInstance(AccountMergeReport::class);
    }

    return $report;
}

/**
 * #285: one module's lines of a report. A real dispatch runs every
 * module's listener, so a module's test asserts only its own lines.
 *
 * @return list<array<string, int|string>>
 */
function identityMergeLines(AccountMergeReport $report, string $module, string $kind = 'moved'): array
{
    return array_values(array_filter(
        $report->toArray()[$kind],
        static fn (array $line): bool => $line['module'] === $module,
    ));
}

/**
 * #529: fire the contract event that projects Messaging's recipient row for
 * the account, so an in-app notice to it can be delivered. Hands the account
 * back for chaining. Shared by EmailUndeliverableStateTest and
 * UndeliverableSuppressionInflowTest.
 */
function identityProjectRecipient(User $user, string $brandId): User
{
    event(new UserRegistered(
        userId: (string) $user->getKey(),
        brandId: $brandId,
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        locale: $user->locale,
        registeredAt: now()->toIso8601String(),
    ));

    return $user;
}

/**
 * #534: an OpenID provider for the console-OIDC tests — discovery, a JWKS
 * with generated RSA keys, a token endpoint handing out signed ID tokens and
 * a userinfo endpoint, all through `Http::fake()`. Shared by every
 * ConsoleOidc* test file, which is why it lives here (tests.md).
 *
 * `acceptRedirect()` plays the provider reading the app's authorization
 * request: it keeps the nonce, so the next ID token carries it. `$claims`
 * are merged over the defaults for every token; a null removes a claim.
 * `$down` makes every endpoint fail to connect.
 */
final class IdentityFakeOidcProvider
{
    public const string ISSUER = 'https://idp.test/application/o/konventix/';

    public const string CLIENT_ID = 'konventix-console';

    public const string CLIENT_SECRET = 'fake-client-secret';

    /** @var array<int, OpenSSLAsymmetricKey> RSA generation is the slow part: once per process and index. */
    private static array $keyPool = [];

    /** @var array<string, OpenSSLAsymmetricKey> kid => private key; the JWKS publishes all of them */
    private array $keys = [];

    private string $currentKid = '';

    public ?string $nonce = null;

    /** @var array<string, mixed> */
    public array $claims = [];

    /** @var array<string, mixed> merged over the discovery document; a null removes the key */
    public array $documentOverrides = [];

    /** @var array<string, mixed>|null null answers with the default subject only */
    public ?array $userinfo = null;

    public bool $down = false;

    public int $discoveryRequests = 0;

    public int $jwksRequests = 0;

    public function __construct()
    {
        $this->rotateKey();
    }

    /** Publishes a new signing key beside the old ones and signs with it from now on. */
    public function rotateKey(): string
    {
        $index = count($this->keys);
        $key = self::$keyPool[$index] ??= openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]) ?: throw new RuntimeException('openssl_pkey_new failed');

        $kid = 'k'.($index + 1);
        $this->keys[$kid] = $key;
        $this->currentKid = $kid;

        return $kid;
    }

    /**
     * The configuration a test sign-in runs against.
     *
     * @param  array<string, mixed>  $overrides  keys of `identity.console_oidc`
     */
    public function configure(array $overrides = []): void
    {
        config(['identity.console_oidc' => array_merge([
            'enabled' => true,
            'enforce' => false,
            'issuer' => self::ISSUER,
            'client_id' => self::CLIENT_ID,
            'client_secret' => self::CLIENT_SECRET,
            'scopes' => 'openid profile email groups',
            'button_label' => 'Single Sign-On',
            'groups_claim' => 'groups',
            'break_glass_emails' => '',
        ], $overrides)]);
    }

    public function fake(): void
    {
        $refuseIfDown = fn (HttpClientRequest $request): mixed => $this->down ? (Http::failedConnection())($request) : null;

        Http::fake([
            self::ISSUER.'.well-known/openid-configuration' => function (HttpClientRequest $request) use ($refuseIfDown): mixed {
                if (($refused = $refuseIfDown($request)) !== null) {
                    return $refused;
                }

                $this->discoveryRequests++;

                return Http::response($this->discoveryDocument());
            },
            self::ISSUER.'jwks' => function (HttpClientRequest $request) use ($refuseIfDown): mixed {
                if (($refused = $refuseIfDown($request)) !== null) {
                    return $refused;
                }

                $this->jwksRequests++;

                return Http::response($this->jwks());
            },
            self::ISSUER.'token' => fn (HttpClientRequest $request): mixed => $refuseIfDown($request) ?? Http::response([
                'access_token' => 'access-1',
                'token_type' => 'Bearer',
                'expires_in' => 300,
                'id_token' => $this->idToken(),
            ]),
            self::ISSUER.'userinfo' => fn (HttpClientRequest $request): mixed => $refuseIfDown($request)
                ?? Http::response($this->userinfo ?? ['sub' => 'subject-1']),
        ]);
    }

    /**
     * Reads the app's authorization redirect the way the provider would and
     * keeps its nonce for the next ID token.
     *
     * @return array<string, string> the redirect's query
     */
    public function acceptRedirect(string $location): array
    {
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->nonce = is_string($query['nonce'] ?? null) ? $query['nonce'] : null;

        /** @var array<string, string> $query */
        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    public function discoveryDocument(): array
    {
        return array_filter(array_merge([
            'issuer' => self::ISSUER,
            'authorization_endpoint' => self::ISSUER.'authorize',
            'token_endpoint' => self::ISSUER.'token',
            'userinfo_endpoint' => self::ISSUER.'userinfo',
            'jwks_uri' => self::ISSUER.'jwks',
            'response_types_supported' => ['code'],
            'id_token_signing_alg_values_supported' => ['RS256'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
        ], $this->documentOverrides), fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array{keys: list<array<string, string>>}
     */
    public function jwks(): array
    {
        $keys = [];

        foreach ($this->keys as $kid => $key) {
            /** @var array{rsa: array{n: string, e: string}} $details */
            $details = openssl_pkey_get_details($key);

            $keys[] = [
                'kty' => 'RSA',
                'use' => 'sig',
                'alg' => 'RS256',
                'kid' => $kid,
                'n' => JWT::urlsafeB64Encode($details['rsa']['n']),
                'e' => JWT::urlsafeB64Encode($details['rsa']['e']),
            ];
        }

        return ['keys' => $keys];
    }

    /**
     * A signed ID token: the defaults, then `$claims`, then `$overrides`.
     *
     * @param  array<string, mixed>  $overrides
     */
    public function idToken(array $overrides = []): string
    {
        $now = time();

        $claims = array_filter(array_merge([
            'iss' => self::ISSUER,
            'sub' => 'subject-1',
            'aud' => self::CLIENT_ID,
            'iat' => $now,
            'exp' => $now + 300,
            'nonce' => $this->nonce,
            'email' => 'staff@example.test',
            'email_verified' => true,
            'name' => 'Staff Member',
            'preferred_username' => 'staff',
            'groups' => ['konventix-admins'],
        ], $this->claims, $overrides), fn (mixed $value): bool => $value !== null);

        return JWT::encode($claims, $this->keys[$this->currentKid], 'RS256', $this->currentKid);
    }
}

/** #534: an operator whose console answers on `$host` (one host per test file). */
function identityOidcOperator(string $host): Operator
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => $host])->save();

    return $operator;
}

/**
 * #534: a role on `$teamId` — the operator's id for an operator role, a
 * brand's id for a brand role (ADR-0029) — granting `$permissions`.
 *
 * @param  list<string>  $permissions
 */
function identityOidcRole(string $teamId, string $name, array $permissions = ['platform.access-admin']): Role
{
    $registrar = app(PermissionRegistrar::class);
    $previous = $registrar->getPermissionsTeamId();
    $registrar->setPermissionsTeamId($teamId);

    try {
        foreach ($permissions as $permission) {
            PermissionModel::query()->firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $role = Role::query()->create(['name' => $name, 'guard_name' => 'web', 'brand_id' => $teamId]);
        $role->givePermissionTo($permissions);
    } finally {
        $registrar->setPermissionsTeamId($previous);
        $registrar->forgetCachedPermissions();
    }

    return $role;
}

/**
 * #534: a console admin of `$operator` holding exactly `$permissions` on an
 * operator role (the role name is unique per call).
 *
 * @param  list<string>  $permissions
 */
function identityOidcConsoleAdmin(Operator $operator, array $permissions): User
{
    $role = identityOidcRole((string) $operator->getKey(), 'Console Admin '.Str::random(6), $permissions);
    $admin = User::factory()->create();

    app(AssignRoleToUser::class)->handle($role, (string) $admin->getKey());

    return $admin;
}

/** #534: one group -> role line; `$brandId` is the role's brand (null for an operator role). */
function identityOidcMap(string $group, Role $role, ?string $brandId = null): ConsoleOidcRoleMapping
{
    return ConsoleOidcRoleMapping::factory()->create([
        'group' => $group,
        'role_id' => (string) $role->getKey(),
        'brand_id' => $brandId,
    ]);
}

/**
 * #534: every role id the account holds, any team, sorted.
 *
 * @return list<string>
 */
function identityOidcRolesOf(User $user): array
{
    return DB::table('model_has_roles')
        ->where('model_type', $user->getMorphClass())
        ->where('model_id', $user->getKey())
        ->orderBy('role_id')
        ->pluck('role_id')
        ->map(strval(...))
        ->all();
}

/**
 * A base64url helper the way the browser and the package spell it.
 */
function passkeyB64(string $raw): string
{
    return Base64UrlSafe::encodeUnpadded($raw);
}

/**
 * An assertion (`navigator.credentials.get()`) as the login page posts it:
 * the shape `Webauthn\AuthenticatorAssertionResponse` deserialises from.
 *
 * @return array<string, mixed>
 */
function passkeyAssertion(string $rawId, string $host = 'localhost'): array
{
    $clientData = json_encode([
        'type' => 'webauthn.get',
        'challenge' => passkeyB64(random_bytes(32)),
        'origin' => 'http://'.$host,
    ], JSON_THROW_ON_ERROR);

    $authenticatorData = hash('sha256', $host, true).chr(0x05).pack('N', 1);

    return [
        'id' => passkeyB64($rawId),
        'rawId' => passkeyB64($rawId),
        'type' => 'public-key',
        'response' => [
            'clientDataJSON' => passkeyB64($clientData),
            'authenticatorData' => passkeyB64($authenticatorData),
            'signature' => passkeyB64(random_bytes(64)),
            'userHandle' => passkeyB64(random_bytes(32)),
        ],
        'clientExtensionResults' => [],
    ];
}

/**
 * #533: Discord switched on and available — every switch on in the
 * configuration and a client pair in the environment. Shared by
 * DiscordProviderTest, SocialSignInSwitchesTest and SocialSignInPagesTest.
 */
function identityEnableDiscord(): void
{
    config([
        'services.discord.client_id' => 'discord-env-client',
        'services.discord.client_secret' => 'discord-env-secret',
        'identity.social.providers.discord' => ['signup' => true, 'login' => true, 'link' => true],
    ]);
}

/**
 * #533: drive the Discord callback as if Discord had answered for
 * `$discordId`. Socialite's own fake stands in for the token exchange and
 * `/users/@me`; everything after the handshake runs for real. Shared by
 * DiscordProviderTest and SocialSignInSwitchesTest.
 */
function identityDiscordCallback(
    object $test,
    string $discordId,
    ?string $email = 'ada@discord.test',
    ?string $globalName = 'Ada L.',
    string $username = 'ada_l',
    string $host = 'localhost',
): TestResponse {
    Socialite::fake('discord', (new SocialiteUser)->setRaw([
        'id' => $discordId,
        'username' => $username,
        'global_name' => $globalName,
        'email' => $email,
        'verified' => $email !== null,
        'avatar' => 'a1b2c3',
    ])->map([
        'id' => $discordId,
        'nickname' => $username,
        'name' => $username,
        'email' => $email,
        'avatar' => 'https://cdn.discordapp.com/avatars/'.$discordId.'/a1b2c3.png',
    ]));

    return $test->get("http://{$host}/auth/discord/callback?code=fake-code&state=fake-state");
}

/**
 * An operator console admin holding `$permissions` through an operator-team role
 * (the console host set, nobody signed in yet). Shared by SaveSocialProviderSettingsTest
 * and the console-page tests of #533.
 *
 * @param  list<string>  $permissions
 * @return array{0: Operator, 1: User}
 */
function identityConsoleAdmin(array $permissions = ['platform.access-admin', 'identity.manage-social-providers']): array
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.console-admin.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    // A unique name: one test may create several of these under one operator team.
    $role = Role::query()->create(['name' => 'Sign-in Admin '.Str::random(6), 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

/**
 * Sign `$admin` in under the operator's team and, unless told not to, resolve the
 * console scope the way the admin host's middleware would.
 */
function identityConsoleSignIn(Operator $operator, User $admin, bool $resolveScope = true): void
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();

    test()->actingAs($admin->fresh());

    if ($resolveScope) {
        app(ConsoleScope::class)->resolve($operator, $admin);
    }
}

/**
 * Dispatches `$action` as a freshly signed-in person and asserts the whole
 * refusal (ADR-0015 "Denials"): `AuthorizationDenied`, the audited
 * `authorization.denied` row carrying the Action's class and capability with
 * the person as actor, and the WARNING log record. For a self-service Action
 * (`platform.authenticated`) pass another person's account: the stranger
 * holds the capability and is refused by the row rule.
 */
function identityAssertDenied(string $action, mixed ...$arguments): void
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
