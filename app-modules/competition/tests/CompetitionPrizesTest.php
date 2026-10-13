<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\SaveCompetitionPrizes;
use Konventix\Competition\Data\CompetitionPrizesInput;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionPrize;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Data\SponsorChoiceData;
use Konventix\Platform\Data\SponsorUsageLineData;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\MediaUsage;
use Konventix\Platform\Sponsors\SponsorUsage;

/**
 * A competition's prizes (competition sponsors and prizes design D-CSP-02,
 * D-CSP-03, D-CSP-07): a placement, a prize text, an optional description,
 * picture and sponsor, in the organizer's order — saved as one list,
 * editable at any time, deciding nothing.
 */
beforeEach(function (): void {
    Storage::fake('media');
});

/** @return list<array{0: string, 1: string, 2: ?string}> placement, prize, description in order */
function competitionPrizeRowsOf(Competition $competition): array
{
    return CompetitionPrize::withoutBrandScope()
        ->where('competition_id', $competition->id)
        ->orderBy('position')
        ->get()
        ->map(fn (CompetitionPrize $prize): array => [$prize->placement, $prize->prize, $prize->description])
        ->all();
}

it('saves the prizes in the submitted order and replaces them on the next save', function (): void {
    $this->withBrand();
    $competition = Competition::factory()->create();
    $save = app(SaveCompetitionPrizes::class);

    $save->handle($competition, competitionPrizes(
        ['placement' => '1. Platz', 'prize' => '50 € Gutschein', 'description' => '  Einzulösen im Shop.  '],
        ['placement' => 'Platz 2–4', 'prize' => 'Mauspad', 'description' => '   '],
    ));

    expect(competitionPrizeRowsOf($competition))->toBe([
        ['1. Platz', '50 € Gutschein', 'Einzulösen im Shop.'],
        ['Platz 2–4', 'Mauspad', null],
    ]);

    // Reorder, edit one, drop one, add one — D-CSP-07: at any time.
    $save->handle($competition, competitionPrizes(
        ['placement' => 'Bester Headshot', 'prize' => 'Headset'],
        ['placement' => '1. Platz', 'prize' => '75 € Gutschein'],
    ));

    expect(competitionPrizeRowsOf($competition))->toBe([
        ['Bester Headshot', 'Headset', null],
        ['1. Platz', '75 € Gutschein', null],
    ]);

    $save->handle($competition, competitionPrizes());

    expect(competitionPrizeRowsOf($competition))->toBe([]);
});

it('refuses blank and too long fields and more than thirty prizes', function (): void {
    $errorsOf = function (array $payload): array {
        try {
            CompetitionPrizesInput::validateAndCreate($payload);
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }

        return [];
    };
    $row = ['placement' => '1. Platz', 'prize' => 'Gutschein', 'description' => null, 'imageMediaId' => null, 'sponsorId' => null];

    expect($errorsOf(['prizes' => [[...$row, 'placement' => '   ']]]))->toContain('prizes.0.placement')
        ->and($errorsOf(['prizes' => [[...$row, 'placement' => str_repeat('x', 61)]]]))->toContain('prizes.0.placement')
        ->and($errorsOf(['prizes' => [[...$row, 'prize' => str_repeat('x', 161)]]]))->toContain('prizes.0.prize')
        ->and($errorsOf(['prizes' => [[...$row, 'description' => str_repeat('x', 501)]]]))->toContain('prizes.0.description')
        ->and($errorsOf(['prizes' => [[...$row, 'sponsorId' => 'not-a-ulid']]]))->toContain('prizes.0.sponsorId')
        ->and($errorsOf(['prizes' => array_fill(0, 31, $row)]))->toContain('prizes')
        ->and($errorsOf(['prizes' => ['first' => $row]]))->toContain('prizes')
        ->and($errorsOf(['prizes' => [[...$row, 'placement' => str_repeat('x', 60), 'prize' => str_repeat('x', 160), 'description' => str_repeat('x', 500)]]]))->toBe([]);
});

it('takes a picture of the brand, refuses another brand\'s and records one usage per picture', function (): void {
    $brand = $this->withBrand();
    $competition = Competition::factory()->create();
    $picture = competitionPrizePicture($brand);

    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'cmp-prizes-picture-other']);
    $foreign = competitionPrizePicture($other);
    $this->withBrand($brand);

    $save = app(SaveCompetitionPrizes::class);
    $usages = fn (string $mediaId): int => MediaUsage::withoutBrandScope()
        ->where('media_item_id', $mediaId)
        ->where('module', 'competition')
        ->where('entity_type', 'competition-prizes')
        ->where('entity_id', $competition->id)
        ->count();

    // One file on two prizes is one usage.
    $save->handle($competition, competitionPrizes(['imageMediaId' => $picture], ['placement' => '2. Platz', 'imageMediaId' => $picture]));
    expect($usages($picture))->toBe(1);

    expect(fn () => $save->handle($competition, competitionPrizes(['imageMediaId' => $foreign])))
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('prizes.0.imageMediaId'));
    expect($usages($picture))->toBe(1);

    $save->handle($competition, competitionPrizes(['placement' => '1. Platz']));
    expect($usages($picture))->toBe(0);
});

it('takes a sponsor the brand offers, refuses any other, and keeps a sponsor the competition\'s prizes already name', function (): void {
    $this->withBrand();
    $competition = Competition::factory()->create();
    $offered = (string) Str::ulid();
    $stranger = (string) Str::ulid();
    competitionFakeSponsorDisplay(choices: [new SponsorChoiceData(id: $offered, name: 'Hexatech', active: true)]);
    $save = app(SaveCompetitionPrizes::class);

    $save->handle($competition, competitionPrizes(['sponsorId' => $offered]));

    expect(fn () => $save->handle($competition, competitionPrizes(['sponsorId' => $stranger])))
        ->toThrow(fn (ValidationException $e) => expect($e->errors()['prizes.0.sponsorId'][0])->toBe('Pick a sponsor of this brand.'));

    // Sponsoring switched off (or the sponsor deactivated) since: the stored
    // sponsor still saves, so the organizer can keep editing the list (R7).
    competitionFakeSponsorDisplay(choices: []);
    app(SaveCompetitionPrizes::class)->handle($competition, competitionPrizes(['sponsorId' => $offered], ['placement' => '2. Platz']));

    expect(CompetitionPrize::withoutBrandScope()->where('competition_id', $competition->id)->orderBy('position')->pluck('sponsor_id')->all())
        ->toBe([$offered, null]);
});

it('counts a sponsor\'s prizes for Sponsoring\'s delete guard', function (): void {
    $brand = $this->withBrand();
    $sponsorId = (string) Str::ulid();
    competitionFakeSponsorDisplay(choices: [new SponsorChoiceData(id: $sponsorId, name: 'Hexatech', active: true)]);
    $save = app(SaveCompetitionPrizes::class);
    $save->handle(Competition::factory()->create(), competitionPrizes(['sponsorId' => $sponsorId]));
    $save->handle(Competition::factory()->create(), competitionPrizes(['sponsorId' => $sponsorId], ['placement' => '2. Platz', 'sponsorId' => $sponsorId]));
    app()->forgetScopedInstances();

    $line = collect(app(SponsorUsage::class)->lines((string) $brand->getKey(), $sponsorId))
        ->first(fn (SponsorUsageLineData $line): bool => $line->label === '{1} Named by :count prize|[0,*] Named by :count prizes');

    expect($line?->count)->toBe(3)
        ->and(app(SponsorUsage::class)->total((string) $brand->getKey(), (string) Str::ulid()))->toBe(0);
});

it('refuses a person without manage-competitions and audits it, and lets a named system actor save', function (): void {
    $this->withBrand();
    $competition = Competition::factory()->create();

    competitionAssertDenied(SaveCompetitionPrizes::class, $competition, competitionPrizes());

    app(ActionDispatcher::class)->as(Actor::system('competition:test'))
        ->dispatch(SaveCompetitionPrizes::class, $competition, competitionPrizes(['placement' => 'Sieger']));

    expect(competitionPrizeRowsOf($competition))->toBe([['Sieger', '50 € Gutschein', null]]);
});

it('refuses a protected or gallery picture of the brand, but keeps one a prize already wears', function (): void {
    $brand = $this->withBrand();
    $competition = Competition::factory()->create();
    $proof = competitionPrizePicture($brand);
    $save = app(SaveCompetitionPrizes::class);

    MediaItem::withoutBrandScope()->whereKey($proof)->update(['access' => MediaAccess::Protected->value]);

    app(RequestMemo::class)->forgetPrefix('media-item:');

    expect(fn () => $save->handle($competition, competitionPrizes(['imageMediaId' => $proof])))
        ->toThrow(fn (ValidationException $e) => expect($e->errors()['prizes.0.imageMediaId'][0])->toBe('A prize picture must be an image from the media library.'));

    MediaItem::withoutBrandScope()->whereKey($proof)->update(['access' => MediaAccess::Library->value]);

    app(RequestMemo::class)->forgetPrefix('media-item:');
    $save->handle($competition, competitionPrizes(['imageMediaId' => $proof]));
    MediaItem::withoutBrandScope()->whereKey($proof)->update(['access' => MediaAccess::Protected->value]);
    app(RequestMemo::class)->forgetPrefix('media-item:');

    // Already worn: a later save of the same list still passes.
    $save->handle($competition, competitionPrizes(['imageMediaId' => $proof, 'prize' => 'Edited']));
    expect(CompetitionPrize::withoutBrandScope()->where('competition_id', $competition->id)->value('prize'))->toBe('Edited');
});

it('refuses a prize list that is not a list', function (): void {
    $this->withBrand();
    $competition = Competition::factory()->create();
    $input = competitionPrizes(['placement' => '1. Platz']);
    $broken = new CompetitionPrizesInput(prizes: [3 => $input->prizes[0]]);

    expect(fn () => app(SaveCompetitionPrizes::class)->handle($competition, $broken))
        ->toThrow(InvalidArgumentException::class, 'The prizes must be a list in display order.');
    expect(CompetitionPrize::withoutBrandScope()->where('competition_id', $competition->id)->count())->toBe(0);
});
