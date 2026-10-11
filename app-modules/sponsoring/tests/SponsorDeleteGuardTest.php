<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Actions\SaveCompetitionPrizes;
use Konventix\Competition\Data\CompetitionPrizesInput;
use Konventix\Competition\Models\Competition;
use Konventix\Platform\Models\StaticPage;
use Konventix\Sponsoring\Actions\DeleteSponsor;
use Konventix\Sponsoring\Actions\SyncCompetitionSponsors;
use Konventix\Sponsoring\Models\CompetitionSummary;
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

/*
 * D-CSP-08: a competition's selection and a competition prize hold a
 * sponsor too. Sponsoring counts its own selection and asks Platform's
 * `SponsorUsage` for prizes; it never reads Competition's table.
 */
it('refuses to delete a sponsor a competition has chosen', function (): void {
    $brand = $this->withBrand();
    $sponsor = Sponsor::factory()->create();
    $competitionId = sponsoringCompetition($brand, sponsoringEvent($brand));
    $summary = CompetitionSummary::query()->where('competition_id', $competitionId)->firstOrFail();
    app(SyncCompetitionSponsors::class)->handle($summary, [$sponsor->id]);

    expect(fn () => app(DeleteSponsor::class)->handle($sponsor))
        ->toThrow(fn (ValidationException $e) => expect($e->errors()['sponsor'][0])->toBe('This sponsor is still chosen for an event or a competition, named by a prize or shown in a page block. Deactivate it instead.'));
    expect(app(SponsorReferences::class)->competitionCount($sponsor))->toBe(1);

    app(SyncCompetitionSponsors::class)->handle($summary, []);
    app(DeleteSponsor::class)->handle($sponsor);

    expect(Sponsor::query()->whereKey($sponsor->id)->exists())->toBeFalse();
});

it('refuses to delete a sponsor a competition prize names', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $sponsor = Sponsor::factory()->create();
    $competition = Competition::factory()->create();
    $prizes = fn (?string $sponsorId): CompetitionPrizesInput => CompetitionPrizesInput::validateAndCreate(['prizes' => [
        ['placement' => '1. Platz', 'prize' => 'Headset', 'description' => null, 'imageMediaId' => null, 'sponsorId' => $sponsorId],
    ]]);
    app(SaveCompetitionPrizes::class)->handle($competition, $prizes($sponsor->id));

    expect(fn () => app(DeleteSponsor::class)->handle($sponsor))->toThrow(ValidationException::class);

    app(SaveCompetitionPrizes::class)->handle($competition, $prizes(null));
    app()->forgetScopedInstances();
    app(DeleteSponsor::class)->handle($sponsor);

    expect(Sponsor::query()->whereKey($sponsor->id)->exists())->toBeFalse();
});

it('tells the edit page how many competitions chose the sponsor and what other modules count', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('sponsoring', $brand);
    $sponsor = Sponsor::factory()->create();
    $competitionId = sponsoringCompetition($brand, sponsoringEvent($brand));
    app(SyncCompetitionSponsors::class)->handle(CompetitionSummary::query()->where('competition_id', $competitionId)->firstOrFail(), [$sponsor->id]);
    app(SaveCompetitionPrizes::class)->handle(Competition::factory()->create(), CompetitionPrizesInput::validateAndCreate(['prizes' => [
        ['placement' => '1. Platz', 'prize' => 'Headset', 'description' => null, 'imageMediaId' => null, 'sponsorId' => $sponsor->id],
    ]]));
    [$operator, $admin] = sponsoringConsoleOperator($brand);

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/sponsors/{$sponsor->id}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('sponsor.competitionCount', 1)
            ->where('sponsor.usages.0.label', '{1} Named by :count prize|[0,*] Named by :count prizes')
            ->where('sponsor.usages.0.count', 1));
});
