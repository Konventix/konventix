<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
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
