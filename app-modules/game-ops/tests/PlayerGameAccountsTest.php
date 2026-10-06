<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\GameOps\Gdpr\PlayerAccountsExporter;
use Konventix\GameOps\Listeners\ProjectPlayerAccount;
use Konventix\GameOps\Models\PlayerGameAccount;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Events\SocialIdentityAnnounced;
use Konventix\Identity\Events\SocialIdentityLinked;
use Konventix\Identity\Events\SocialIdentityUnlinked;
use Konventix\Identity\Events\UserAnonymized;

/**
 * `game_ops_player_accounts` (design §4.3): the SteamID64 a handler needs,
 * projected from Identity's events and never read from Identity's tables
 * (ADR-0004). Ungated — the events carry no brand — idempotent and
 * replayable, and erased with the person.
 */
function playerAccountsRow(string $userId): ?PlayerGameAccount
{
    return PlayerGameAccount::query()->where('user_id', $userId)->where('provider', 'steam')->first();
}

it('projects a link with its SteamID64, once however often it is heard', function (): void {
    $userId = (string) Str::ulid();

    event(new SocialIdentityLinked(userId: $userId, provider: 'steam', providerUserId: '76561198000000001'));
    event(new SocialIdentityLinked(userId: $userId, provider: 'steam', providerUserId: '76561198000000001'));

    expect(PlayerGameAccount::query()->where('user_id', $userId)->count())->toBe(1)
        ->and(playerAccountsRow($userId)?->provider_user_id)->toBe('76561198000000001');
});

it('projects only Steam, live and from the backfill, because no handler needs another provider', function (): void {
    $userId = (string) Str::ulid();

    event(new SocialIdentityLinked(userId: $userId, provider: 'discord', providerUserId: '80351110224678912'));
    event(new SocialIdentityAnnounced(userId: $userId, provider: 'github', linkedAt: '2026-01-02T03:04:05+00:00', providerUserId: '583231'));
    event(new SocialIdentityLinked(userId: $userId, provider: 'steam', providerUserId: '76561198000000009'));

    expect(PlayerGameAccount::query()->where('user_id', $userId)->pluck('provider')->all())->toBe(['steam']);
});

it('backfills from the widened SocialIdentityAnnounced, taking Identity\'s link time, and skips an announcement without an id', function (): void {
    $userId = (string) Str::ulid();

    event(new SocialIdentityAnnounced(userId: $userId, provider: 'steam', linkedAt: '2026-01-02T03:04:05+00:00'));

    expect(playerAccountsRow($userId))->toBeNull();

    event(new SocialIdentityAnnounced(userId: $userId, provider: 'steam', linkedAt: '2026-01-02T03:04:05+00:00', providerUserId: '76561198000000002'));
    event(new SocialIdentityAnnounced(userId: $userId, provider: 'steam', linkedAt: '2026-01-02T03:04:05+00:00', providerUserId: '76561198000000002'));

    $row = playerAccountsRow($userId);

    expect(PlayerGameAccount::query()->where('user_id', $userId)->count())->toBe(1)
        ->and($row?->provider_user_id)->toBe('76561198000000002')
        ->and($row?->linked_at?->toIso8601String())->toBe('2026-01-02T03:04:05+00:00');
});

it('lets the newer statement win when a provider account appears under another person', function (): void {
    $first = (string) Str::ulid();
    $second = (string) Str::ulid();

    event(new SocialIdentityLinked(userId: $first, provider: 'steam', providerUserId: '76561198000000003'));
    event(new SocialIdentityLinked(userId: $second, provider: 'steam', providerUserId: '76561198000000003'));

    expect(playerAccountsRow($first))->toBeNull()
        ->and(playerAccountsRow($second)?->provider_user_id)->toBe('76561198000000003');
});

it('drops an unlinked account', function (): void {
    $userId = (string) Str::ulid();
    event(new SocialIdentityLinked(userId: $userId, provider: 'steam', providerUserId: '76561198000000004'));

    event(new SocialIdentityUnlinked(userId: $userId, provider: 'steam'));

    expect(playerAccountsRow($userId))->toBeNull();
});

it('moves a merged account\'s link to the survivor unless the survivor has its own', function (): void {
    $survivor = (string) Str::ulid();
    $merged = (string) Str::ulid();
    event(new SocialIdentityLinked(userId: $merged, provider: 'steam', providerUserId: '76561198000000005'));

    event(new AccountsMerged(survivingUserId: $survivor, mergedUserId: $merged, performedByUserId: (string) Str::ulid(), mergedAt: now()->toIso8601String()));

    expect(playerAccountsRow($merged))->toBeNull()
        ->and(playerAccountsRow($survivor)?->provider_user_id)->toBe('76561198000000005');

    $another = (string) Str::ulid();
    event(new SocialIdentityLinked(userId: $another, provider: 'steam', providerUserId: '76561198000000006'));

    event(new AccountsMerged(survivingUserId: $survivor, mergedUserId: $another, performedByUserId: (string) Str::ulid(), mergedAt: now()->toIso8601String()));

    expect(playerAccountsRow($survivor)?->provider_user_id)->toBe('76561198000000005')
        ->and(playerAccountsRow($another))->toBeNull();
});

it('projects without any brand context or module activation, because the events carry no brand', function (): void {
    // Derivation: no withBrand(), no activateModule() in this test at all.
    $userId = (string) Str::ulid();

    app(ProjectPlayerAccount::class)->handleLinked(new SocialIdentityLinked(userId: $userId, provider: 'steam', providerUserId: '76561198000000007'));

    expect(playerAccountsRow($userId))->not->toBeNull();
});

it('forgets an anonymized person', function (): void {
    $userId = (string) Str::ulid();
    event(new SocialIdentityLinked(userId: $userId, provider: 'steam', providerUserId: '76561198000000008'));

    event(new UserAnonymized(userId: $userId, anonymizedAt: now()->toIso8601String()));

    expect(playerAccountsRow($userId))->toBeNull();
});

it('exports and deletes the person\'s accounts through the GDPR registry', function (): void {
    $userId = (string) Str::ulid();
    event(new SocialIdentityLinked(userId: $userId, provider: 'steam', providerUserId: '76561198000000009'));

    $handler = app(GdprHandlerRegistry::class)->get('game-ops');

    expect($handler)->toBeInstanceOf(PlayerAccountsExporter::class)
        ->and($handler->exportFor(SubjectRef::forUser($userId)))->toMatchArray([
            'player_accounts' => [[
                'provider' => 'steam',
                'provider_user_id' => '76561198000000009',
                'linked_at' => playerAccountsRow($userId)?->linked_at?->toIso8601String(),
            ]],
        ])
        ->and($handler->exportFor(SubjectRef::forEmail('nobody@example.test')))->toBe([]);

    $handler->delete(SubjectRef::forUser($userId), DeletionMode::Anonymize);
    $handler->delete(SubjectRef::forUser($userId), DeletionMode::Erase);

    expect(playerAccountsRow($userId))->toBeNull();
});
