<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Platform\Models\StaticPage;
use Konventix\Sponsoring\Actions\DeleteSponsor;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Support\SponsorReferences;

/**
 * D-SPO-05's page half: a sponsor that a page block shows cannot be
 * deleted, whichever of the two blocks holds it. Platform answers which
 * pages (`BlockReferences`); Sponsoring never reads a page itself.
 */
it('refuses to delete a sponsor a page block still shows, whichever block holds it', function (): void {
    $this->withBrand();
    $listed = Sponsor::factory()->create();
    $presented = Sponsor::factory()->create();
    $page = StaticPage::factory()->create(['blocks' => [
        ['type' => 'sponsors', 'data' => ['sponsorIds' => [$listed->id], 'heading' => null, 'logoSize' => 'small']],
        ['type' => 'sponsor-hero', 'data' => ['sponsorId' => $presented->id, 'headline' => null, 'text' => null]],
    ]]);

    foreach ([$listed, $presented] as $sponsor) {
        expect(fn () => app(DeleteSponsor::class)->handle($sponsor))
            ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('sponsor'));
    }

    // One page holds $listed in its "sponsors" block: one page, not one block.
    expect(app(SponsorReferences::class)->pageCount($listed))->toBe(1)
        ->and(app(SponsorReferences::class)->isReferenced($listed))->toBeTrue();

    $page->forceFill(['blocks' => []])->save();
    app(DeleteSponsor::class)->handle($listed);

    expect(Sponsor::query()->whereKey($listed->id)->exists())->toBeFalse();
});

it('tells the edit page on how many pages the sponsor is used', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $sponsor = Sponsor::factory()->create();
    StaticPage::factory()->create(['blocks' => [['type' => 'sponsor-hero', 'data' => ['sponsorId' => $sponsor->id, 'headline' => null, 'text' => null]]]]);
    StaticPage::factory()->create(['blocks' => [['type' => 'sponsors', 'data' => ['sponsorIds' => [$sponsor->id], 'heading' => null, 'logoSize' => 'large']]]]);
    [$operator, $admin] = sponsoringConsoleOperator($brand);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/sponsors/{$sponsor->id}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sponsor.pageCount', 2)
            ->where('sponsor.eventCount', 0));
});

it('refuses the console delete of a page-referenced sponsor, for an operator user and for a brand user', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $sponsor = Sponsor::factory()->create();
    // A draft page: it blocks deletion on purpose.
    StaticPage::factory()->create(['published_at' => null, 'blocks' => [['type' => 'sponsor-hero', 'data' => ['sponsorId' => $sponsor->id, 'headline' => null, 'text' => null]]]]);
    [$operator, $admin] = sponsoringConsoleOperator($brand);
    $brandUser = brandConsoleUser($brand, ['platform.access-admin', 'sponsoring.manage-sponsors']);
    $url = "http://{$operator->admin_host}/admin/sponsors/{$sponsor->id}";

    $this->actingAs($admin)->from("{$url}/edit")->delete($url)->assertSessionHasErrors('sponsor');
    $this->actingAs($brandUser)->from("{$url}/edit")->delete($url)->assertSessionHasErrors('sponsor');

    expect(Sponsor::withoutBrandScope()->whereKey($sponsor->id)->exists())->toBeTrue();
});
