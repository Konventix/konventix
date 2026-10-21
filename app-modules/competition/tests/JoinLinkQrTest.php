<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Actions\JoinTeamByCode;
use Konventix\Competition\Actions\RegenerateInviteCode;
use Konventix\Competition\Teams\JoinLink;
use Konventix\Competition\Teams\JoinLinkQr;
use Konventix\Identity\Models\User;

/**
 * The captain's team page shows the join link as a QR code (D-CMP-47): the
 * deep link `/my/tournaments/join?code=` on the brand's own host, rendered
 * server-side with `bacon/bacon-qr-code`, for the captain and nobody else.
 *
 * Helper names prefixed: Pest helpers are process-global (`.ai/rules/tests.md`).
 */
function joinLinkQrPlayer(string $eventId, string $brandId): User
{
    $user = User::factory()->create();

    competitionEligibleUser($eventId, $brandId, (string) $user->getKey());

    return $user;
}

it('gives the captain the join link and its QR code, and a member neither', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $captain = joinLinkQrPlayer($eventId, $brand->id);
    $member = joinLinkQrPlayer($eventId, $brand->id);

    $team = app(CreateTeam::class)->handle($brand->id, $eventId, 'Die Kellerkinder', (string) $captain->getKey());
    app(JoinTeamByCode::class)->handle($brand->id, (string) $team->invite_code, (string) $member->getKey());

    $this->actingAs($captain)
        ->get('/my/tournaments')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('competition/my/Tournaments')
            ->where('teams.0.joinUrl', fn ($url) => str_starts_with((string) $url, 'http')
                && str_ends_with((string) $url, '/my/tournaments/join?code='.$team->invite_code))
            ->where('teams.0.joinQrSvg', fn ($svg) => str_starts_with((string) $svg, '<svg')
                && ! str_contains((string) $svg, '<?xml')));

    $this->app->forgetScopedInstances();

    // The code is the secret; so is the picture of it.
    $this->actingAs($member)
        ->get('/my/tournaments')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('teams.0.inviteCode', null)
            ->where('teams.0.joinUrl', null)
            ->where('teams.0.joinQrSvg', null));
});

it('follows the code: a new code is a new link and a different picture', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $captain = joinLinkQrPlayer($eventId, $brand->id);

    $team = app(CreateTeam::class)->handle($brand->id, $eventId, 'Die Kellerkinder', (string) $captain->getKey());
    $before = app(JoinLink::class)->for($brand->id, (string) $team->invite_code);
    $svgBefore = app(JoinLinkQr::class)->svg((string) $before);

    app(RegenerateInviteCode::class)->handle($team);

    $after = app(JoinLink::class)->for($brand->id, (string) $team->refresh()->invite_code);

    expect($after)->not->toBe($before)
        ->and($after)->toEndWith('?code='.$team->invite_code)
        ->and(app(JoinLinkQr::class)->svg((string) $after))->not->toBe($svgBefore);
});

it('renders a QR code for any link as bare SVG with a quiet zone', function (): void {
    $svg = app(JoinLinkQr::class)->svg('https://sxlan.example/my/tournaments/join?code=ABCD2345');

    expect($svg)->toStartWith('<svg')
        ->and($svg)->toContain('viewBox')
        // Deterministic: the same link, the same picture.
        ->and(app(JoinLinkQr::class)->svg('https://sxlan.example/my/tournaments/join?code=ABCD2345'))->toBe($svg);
});

it('normalizes the code it puts in the link', function (): void {
    $brand = $this->withBrand();

    expect(app(JoinLink::class)->for($brand->id, 'ab-cd 2345'))->toEndWith('/my/tournaments/join?code=ABCD2345')
        ->and(app(JoinLink::class)->for((string) Str::ulid(), 'ABCD2345'))->toBeNull();
});
