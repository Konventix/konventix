<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Identity\Actions\MergeUserAccounts;
use Konventix\Identity\Models\User;

/**
 * #285 (spec B8, ruling CN8): API tokens the closed account issued stay as
 * they are (actor column), and every one still usable is listed in the
 * merge report as a conflict "still active, review".
 */
it('lists the closed account\'s usable tokens as conflicts and moves none', function (): void {
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $live = ApiToken::factory()->create(['issued_by_user_id' => $closed]);
    ApiToken::factory()->create(['issued_by_user_id' => $closed])->forceFill(['revoked_at' => now()])->save();
    ApiToken::factory()->create(['issued_by_user_id' => $closed, 'expires_at' => now()->subDay()]);
    ApiToken::factory()->create(['issued_by_user_id' => $survivor]);

    $report = identityMergeDispatch($survivor, $closed);

    expect(identityMergeLines($report, 'extensibility', 'conflicts'))->toBe([
        ['module' => 'extensibility', 'what' => 'API token issued by the closed account', 'resolution' => 'Still active, review'],
    ])
        ->and(identityMergeLines($report, 'extensibility'))->toBe([])
        ->and($live->refresh()->issued_by_user_id)->toBe($closed);
});

it('lists one conflict per live token', function (): void {
    $closed = (string) Str::ulid();
    ApiToken::factory()->count(2)->create(['issued_by_user_id' => $closed]);

    $report = identityMergeDispatch((string) Str::ulid(), $closed);

    expect(identityMergeLines($report, 'extensibility', 'conflicts'))->toHaveCount(2);
});

it('lists the token in a preview and changes nothing', function (): void {
    $survivor = User::factory()->create(['email' => 'kept@tokenmerge.test']);
    $closed = User::factory()->create(['email' => 'closed@tokenmerge.test']);
    $admin = User::factory()->create();
    $token = ApiToken::factory()->create(['issued_by_user_id' => $closed->getKey()]);

    $report = app(MergeUserAccounts::class)->preview($survivor, 'closed@tokenmerge.test', $admin);

    expect(array_column(identityMergeLines($report, 'extensibility', 'conflicts'), 'what'))->toBe(['API token issued by the closed account'])
        ->and($token->refresh()->issued_by_user_id)->toBe((string) $closed->getKey())
        ->and($token->revoked_at)->toBeNull();
});
