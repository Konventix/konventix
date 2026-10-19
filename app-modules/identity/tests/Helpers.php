<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Laravel\Socialite\Two\User as SocialiteUser;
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
