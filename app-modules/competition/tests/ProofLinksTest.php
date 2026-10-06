<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Actions\ConfirmMatchResult;
use Konventix\Competition\Actions\ReportMatchResult;
use Konventix\Competition\Data\MatchReportData;
use Konventix\Competition\Models\Entrant;
use Konventix\Identity\Models\User;

/**
 * #322: every page that shows a proof links to Competition's own routes —
 * never to the library's `/media/{id}`, which answers 404 for protected
 * media. The architecture guard for the same rule is in ArchitectureTest.
 */
it('hands the desk the proof route for each claim that carries a proof', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, $match, $sides, $proof, $members] = competitionMatchWithProof((string) $brand->getKey());

    // The other side claims something else, without a proof: a dispute.
    app(ReportMatchResult::class)->handle(
        $match,
        Entrant::query()->findOrFail($sides[2]),
        new MatchReportData(scores: [1 => 9, 2 => 16]),
        $members[$sides[2]],
    );

    [, $admin] = competitionOperator([
        'platform.access-admin',
        'competition.view-competitions',
        'competition.record-results',
    ]);

    $this->actingAs($admin)
        ->get('http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/desk')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('desk.disputes.0.reports', 2)
            ->where('desk.disputes.0.reports.0.proofUrl', '/admin/competitions/'.$competition->getKey().'/proofs/'.$proof)
            ->where('desk.disputes.0.reports.1.proofUrl', null));
});

it('offers no proof link to a console reader the desk proof route would refuse', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, $match, $sides, , $members] = competitionMatchWithProof((string) $brand->getKey());

    app(ReportMatchResult::class)->handle(
        $match,
        Entrant::query()->findOrFail($sides[2]),
        new MatchReportData(scores: [1 => 9, 2 => 16]),
        $members[$sides[2]],
    );

    [, $viewer] = competitionOperator(['platform.access-admin', 'competition.view-competitions', 'competition.check-in-entrants']);

    $this->actingAs($viewer)
        ->get('http://admin.tournaments.test/admin/competitions/'.$competition->getKey().'/desk')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('desk.disputes.0.reports.0.proofUrl', null));
});

it('links a reported proof in the history the sides read, and only there', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, $match, $sides, $proof] = competitionMatchWithProof((string) $brand->getKey());
    $reader = competitionProofMember(Entrant::query()->findOrFail($sides[2]));
    $stranger = User::factory()->create();

    $url = '/events/event-'.strtolower((string) $competition->event_id).'/tournaments/'.$competition->slug.'/matches/'.$match->getKey();

    $this->actingAs($reader)
        ->get($url)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.history.0.kind', 'reported')
            ->where('page.history.0.proofUrl', '/tournaments/'.$competition->getKey().'/proofs/'.$proof));

    // Somebody on no side is shown no history, so no link either.
    $this->app->forgetScopedInstances();

    $this->actingAs($stranger)
        ->get($url)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('page.history', []));
});

it('links no history row to a proof that no current report carries any more', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, $match, $sides, , $members] = competitionMatchWithProof((string) $brand->getKey());
    $reader = competitionProofMember(Entrant::query()->findOrFail($sides[2]));

    // Side 1 files its claim again, this time without a proof: its row no
    // longer carries the first one, and the proof route would answer 404.
    app(ReportMatchResult::class)->handle(
        $match->refresh(),
        Entrant::query()->findOrFail($sides[1]),
        new MatchReportData(scores: [1 => 15, 2 => 9]),
        $members[$sides[1]],
    );

    $url = '/events/event-'.strtolower((string) $competition->event_id).'/tournaments/'.$competition->slug.'/matches/'.$match->getKey();

    $this->actingAs($reader)
        ->get($url)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.history.0.kind', 'reported')
            ->where('page.history.0.proofUrl', null)
            ->where('page.history.1.proofUrl', null));
});

it('hands a history row no proof link when it is not a report or the report carried no proof', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Storage::fake('media');

    [$competition, $match, $sides, $proof, $members] = competitionMatchWithProof((string) $brand->getKey());
    $reader = competitionProofMember(Entrant::query()->findOrFail($sides[2]));

    // The other side confirms: a row that is not a `reported` one.
    app(ConfirmMatchResult::class)->handle($match->refresh(), Entrant::query()->findOrFail($sides[2]), $members[$sides[2]]);

    $url = '/events/event-'.strtolower((string) $competition->event_id).'/tournaments/'.$competition->slug.'/matches/'.$match->getKey();

    $this->actingAs($reader)
        ->get($url)
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($competition, $proof): void {
            $rows = collect($page->toArray()['props']['page']['history']);

            expect($rows->firstWhere('kind', 'reported')['proofUrl'])->toBe('/tournaments/'.$competition->getKey().'/proofs/'.$proof)
                ->and($rows->reject(fn (array $row): bool => $row['kind'] === 'reported')->pluck('proofUrl')->unique()->all())->toBe([null]);
        });
});
