<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Sponsoring\Actions\SyncCompetitionSponsors;
use Konventix\Sponsoring\Models\CompetitionSponsor;
use Konventix\Sponsoring\Models\CompetitionSummary;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * A competition's ordered pick of its brand's sponsors (competition
 * sponsors and prizes design D-CSP-01, D-CSP-06): one save for choice and
 * order, sponsors of the competition's own brand only, under the event
 * sponsors capability.
 */
function sponsoringCompetitionSummary(string $competitionId): CompetitionSummary
{
    return CompetitionSummary::withoutBrandScope()->where('competition_id', $competitionId)->firstOrFail();
}

/** @return list<string> */
function sponsoringCompetitionSelectionOf(string $competitionId): array
{
    return CompetitionSponsor::withoutBrandScope()->where('competition_id', $competitionId)->orderBy('position')->pluck('sponsor_id')->all();
}

it('saves the submitted order and replaces it on the next save', function (): void {
    $brand = $this->withBrand();
    $competitionId = sponsoringCompetition($brand, sponsoringEvent($brand));
    [$a, $b, $c] = Sponsor::factory()->count(3)->create()->all();
    $sync = app(SyncCompetitionSponsors::class);

    $sync->handle(sponsoringCompetitionSummary($competitionId), [$b->id, $a->id]);
    expect(sponsoringCompetitionSelectionOf($competitionId))->toBe([$b->id, $a->id]);

    $sync->handle(sponsoringCompetitionSummary($competitionId), [$c->id, $b->id]);
    expect(sponsoringCompetitionSelectionOf($competitionId))->toBe([$c->id, $b->id]);

    $sync->handle(sponsoringCompetitionSummary($competitionId), []);
    expect(sponsoringCompetitionSelectionOf($competitionId))->toBe([]);
});

it('refuses a duplicate or another brand\'s sponsor and keeps the previous selection', function (): void {
    $brand = $this->withBrand();
    $competitionId = sponsoringCompetition($brand, sponsoringEvent($brand));
    $mine = Sponsor::factory()->create();

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'spo-competition-select-other']);
    $this->withBrand($other);
    $foreign = Sponsor::factory()->create();
    $this->withBrand($brand);

    $sync = app(SyncCompetitionSponsors::class);
    $sync->handle(sponsoringCompetitionSummary($competitionId), [$mine->id]);

    expect(fn () => $sync->handle(sponsoringCompetitionSummary($competitionId), [$mine->id, $mine->id]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('sponsorIds'));
    expect(fn () => $sync->handle(sponsoringCompetitionSummary($competitionId), [$foreign->id]))
        ->toThrow(fn (ValidationException $e) => expect($e->errors()['sponsorIds'][0])->toBe('Pick sponsors of this competition’s brand.'));

    expect(sponsoringCompetitionSelectionOf($competitionId))->toBe([$mine->id]);
});

it('refuses a person without the event sponsors capability and audits it', function (): void {
    $brand = $this->withBrand();
    $competitionId = sponsoringCompetition($brand, sponsoringEvent($brand));

    sponsoringAssertDenied(SyncCompetitionSponsors::class, sponsoringCompetitionSummary($competitionId), []);
});

it('lets a named system actor save', function (): void {
    $brand = $this->withBrand();
    $competitionId = sponsoringCompetition($brand, sponsoringEvent($brand));
    $sponsor = Sponsor::factory()->create();

    app(ActionDispatcher::class)->as(Actor::system('sponsoring:test'))
        ->dispatch(SyncCompetitionSponsors::class, sponsoringCompetitionSummary($competitionId), [$sponsor->id]);

    expect(sponsoringCompetitionSelectionOf($competitionId))->toBe([$sponsor->id]);
});
