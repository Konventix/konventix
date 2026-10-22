<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Events\CompetitionAnnounced;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Actions\PublishPlan;
use Konventix\Resources\Gdpr\ResourcesGdprHandler;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceCompetitionEntrant;
use Konventix\Resources\Models\ResourceType;

/**
 * F3d (D-RES-05): the organiser's plan view says on a seat who sits there —
 * the name (already in the occupancy), the team and the competition status,
 * from Resources' own read models of Competition's events. The overlay data
 * travels with the plan view's prop and poll, which are `view-resources`
 * (the console, ADR-0065 §1: real names are the console's); the editor's
 * occupancy (`manage-plans`) stays without it, and the public seat plan
 * (D-RES-07) stays identity-free — names there are D-RES-08's opt-in, not
 * this slice. Helpers are prefixed `seatOverlay`.
 */
function seatOverlayViewer(): array
{
    return ['platform.access-admin', 'resources.view-resources'];
}

/**
 * A published plan "Hall A" of a listed event with three places: A-01 is
 * Berta's (in team Fragzone, checked in to the running CS2 Cup, and withdrawn
 * from the Pub Quiz), A-02 Carl's (in no competition), A-03 free.
 *
 * @return array{eventId: string, plan: Plan, berta: User, carl: User, places: array<string, string>, entrantId: string}
 */
function seatOverlayScene(Brand $brand): array
{
    $eventId = seatingEventWindow($brand, 'SXLan 2027');
    seatingListPublicly($eventId, $brand->getKey());
    $type = ResourceType::factory()->forEvent($eventId)->create(['name' => 'Standard']);
    $plan = Plan::factory()->create(['event_id' => $eventId, 'name' => 'Hall A']);
    seatingSave($plan, seatingDocument([
        seatingPlace($type->id, 'A-01', ['x' => 1000, 'y' => 3000]),
        seatingPlace($type->id, 'A-02', ['x' => 2000, 'y' => 3000]),
        seatingPlace($type->id, 'A-03', ['x' => 3000, 'y' => 3000]),
    ]));
    app(PublishPlan::class)->handle($plan);
    $rows = seatingPlaces($plan)->keyBy('ref');
    $window = seatingWindow($eventId, $brand->getKey());

    $berta = User::factory()->create(['name' => 'Berta Beispiel']);
    $carl = User::factory()->create(['name' => 'Carl Contoso']);

    foreach ([$berta, $carl] as $index => $person) {
        BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $person->getKey()]);
        $registrationId = (string) Str::ulid();
        $claim = seatingClaim($eventId, $registrationId, $person->getKey(), [$type->id]);
        seatingBooking($rows['A-0'.($index + 1)], $window, $registrationId, $claim);
    }

    $cup = ['entrantId' => (string) Str::ulid(), 'competitionId' => (string) Str::ulid(), 'teamId' => (string) Str::ulid(), 'eventId' => $eventId];
    $quiz = ['entrantId' => (string) Str::ulid(), 'competitionId' => (string) Str::ulid(), 'teamId' => (string) Str::ulid(), 'eventId' => $eventId];
    event(new CompetitionAnnounced($cup['competitionId'], $eventId, $brand->getKey(), 'CS2 Cup', 'cs2-cup', 'running', null, true));
    event(new CompetitionAnnounced($quiz['competitionId'], $eventId, $brand->getKey(), 'Pub Quiz', 'pub-quiz', 'published', null, true));
    seatingEntrantRegistered($brand->getKey(), $cup, [$berta->getKey(), (string) Str::ulid()], teamName: 'Fragzone');
    seatingEntrantUpdated($brand->getKey(), $cup, [$berta->getKey(), (string) Str::ulid()], state: 'checked_in', teamName: 'Fragzone');
    seatingEntrantAnnounced($brand->getKey(), $quiz, [$berta->getKey()], state: 'withdrawn', teamName: 'Quizzers');

    return [
        'eventId' => $eventId,
        'plan' => $plan,
        'berta' => $berta,
        'carl' => $carl,
        'places' => $rows->map(fn ($row): string => $row->getKey())->all(),
        'entrantId' => $cup['entrantId'],
    ];
}

it('puts the occupant\'s teams and competition status into the plan view\'s prop for view-resources', function (): void {
    $brand = $this->withBrand();
    $scene = seatOverlayScene($brand);
    [, $viewer] = seatingOperator(seatOverlayViewer());
    $a01 = 'view.occupancy.places.'.$scene['places']['A-01'];

    $this->actingAs($viewer)
        ->get("http://admin.seating.test/admin/events/{$scene['eventId']}/seating/plan")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/seating/PlanView')
            ->where($a01.'.holderName', 'Berta Beispiel')
            ->has($a01.'.competitionEntries', 2)
            ->where($a01.'.competitionEntries.0.competitionName', 'CS2 Cup')
            ->where($a01.'.competitionEntries.0.teamName', 'Fragzone')
            ->where($a01.'.competitionEntries.0.status', 'playing')
            ->where($a01.'.competitionEntries.1.competitionName', 'Pub Quiz')
            ->where($a01.'.competitionEntries.1.status', 'withdrawn')
            ->where('view.occupancy.places.'.$scene['places']['A-02'].'.holderName', 'Carl Contoso')
            ->has('view.occupancy.places.'.$scene['places']['A-02'].'.competitionEntries', 0)
            ->has('view.occupancy.places.'.$scene['places']['A-03'].'.competitionEntries', 0));
});

it('keeps the overlay data current in the poll, the beamer page and the embedding\'s plan data', function (): void {
    $brand = $this->withBrand();
    $scene = seatOverlayScene($brand);
    [, $viewer] = seatingOperator(seatOverlayViewer());
    $place = $scene['places']['A-01'];

    $poll = $this->actingAs($viewer)
        ->getJson("http://admin.seating.test/admin/seating/plans/{$scene['plan']->getKey()}/occupancy")
        ->assertOk();
    expect($poll->json("places.{$place}.competitionEntries.0"))->toBe([
        'competitionId' => $poll->json("places.{$place}.competitionEntries.0.competitionId"),
        'competitionName' => 'CS2 Cup',
        'teamName' => 'Fragzone',
        'status' => 'playing',
    ]);

    $this->actingAs($viewer)
        ->getJson("http://admin.seating.test/admin/events/{$scene['eventId']}/seating/plan-data")
        ->assertOk()
        ->assertJsonPath("occupancy.places.{$place}.competitionEntries.0.teamName", 'Fragzone');

    $this->actingAs($viewer)
        ->get("http://admin.seating.test/admin/events/{$scene['eventId']}/seating/beamer")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/seating/PlanBeamer')
            ->where("view.occupancy.places.{$place}.competitionEntries.0.status", 'playing'));
});

it('answers 403 without view-resources and leaves the editor\'s occupancy without overlay data', function (): void {
    $brand = $this->withBrand();
    $scene = seatOverlayScene($brand);
    [$operator, $planner] = seatingOperator(['platform.access-admin', 'resources.manage-plans']);

    foreach ([
        "/admin/events/{$scene['eventId']}/seating/plan",
        "/admin/events/{$scene['eventId']}/seating/plan-data",
        "/admin/seating/plans/{$scene['plan']->getKey()}/occupancy",
    ] as $path) {
        $this->actingAs($planner)->get('http://admin.seating.test'.$path)->assertForbidden();
    }

    // The editor's own endpoint names the holder as it always did, and no more.
    $editor = $this->actingAs($planner)
        ->getJson("http://admin.seating.test/admin/plans/{$scene['plan']->getKey()}/occupancy")
        ->assertOk();

    expect($editor->json('places.'.$scene['places']['A-01'].'.holderName'))->toBe('Berta Beispiel')
        ->and($editor->json('places.'.$scene['places']['A-01'].'.competitionEntries'))->toBe([])
        ->and($editor->getContent())->not->toContain('Fragzone')
        ->and($editor->getContent())->not->toContain('CS2 Cup');

    // The same planner with view-resources gets them on the plan view's path.
    $both = seatingOperatorUser($operator, ['platform.access-admin', 'resources.manage-plans', 'resources.view-resources']);
    $this->actingAs($both)
        ->getJson("http://admin.seating.test/admin/seating/plans/{$scene['plan']->getKey()}/occupancy")
        ->assertOk()
        ->assertJsonPath('places.'.$scene['places']['A-01'].'.competitionEntries.0.teamName', 'Fragzone');
});

it('keeps the public seat plan free of names, teams and competitions', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatOverlayScene($brand);
    $url = '/seatplans/'.$scene['eventId'].'/'.$scene['plan']->getKey();

    foreach ([$url, $url.'/occupancy'] as $path) {
        $body = (string) $this->getJson($path)->assertOk()->getContent();

        foreach (['Berta', 'Beispiel', 'Carl', 'Fragzone', 'Quizzers', 'CS2 Cup', 'Pub Quiz', 'checked_in', 'playing', $scene['berta']->getKey(), $scene['entrantId']] as $identity) {
            expect($body)->not->toContain($identity);
        }
    }
});

it('exports the rosters the overlay knows the person on, and erases the person from them', function (): void {
    $brand = $this->withBrand();
    $scene = seatOverlayScene($brand);
    $handler = app(ResourcesGdprHandler::class);
    $subject = SubjectRef::forUser($scene['berta']->getKey());

    $export = $handler->exportFor($subject)['competition_entries'];

    expect(array_map(fn (array $entry): array => [$entry['team'], $entry['state']], $export))
        ->toEqualCanonicalizing([['Fragzone', 'checked_in'], ['Quizzers', 'withdrawn']])
        ->and(json_encode($export))->not->toContain('member');

    $handler->delete($subject, DeletionMode::Anonymize);

    $entry = ResourceCompetitionEntrant::withoutBrandScope()->findOrFail($scene['entrantId']);

    expect($entry->member_user_ids)->toHaveCount(1)
        ->and($entry->member_user_ids)->not->toContain($scene['berta']->getKey())
        ->and($entry->team_name)->toBe('Fragzone')
        ->and($handler->exportFor($subject)['competition_entries'])->toBe([]);
});
