<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Models\Admission;
use Konventix\Competition\Actions\CreateTeam;
use Konventix\Competition\Enums\CompetitionStatus;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * "Dieses Ticket mir zuweisen" (D-CMP-49): a booking's tickets have no
 * holder until somebody is named on them, so a buyer who never said "this
 * one is mine" holds nothing and cannot sign up. The competition page and
 * the join form offer that one click on Admission's own
 * `admission.holder.store`; after it the signup goes on. Nothing is assigned
 * automatically and Competition writes nothing for it.
 *
 * Helper names prefixed `unnamedTicket*` (`.ai/rules/tests.md`).
 */

/**
 * A ticket of the event bought by `$buyerUserId` and named on nobody, as
 * Admission writes and announces it. Returns the admission.
 */
function unnamedTicketBought(string $brandId, string $eventId, string $buyerUserId): Admission
{
    /** @var Admission $admission */
    $admission = Admission::factory()->forRegistration((string) Str::ulid())->create([
        'brand_id' => $brandId,
        'event_id' => $eventId,
        'buyer_user_id' => $buyerUserId,
        'holder_user_id' => null,
    ]);

    event(new AdmissionIssued(
        admissionId: $admission->id,
        registrationId: (string) $admission->registration_id,
        eventId: $eventId,
        brandId: $brandId,
        role: 'visitor',
        holderUserId: null,
        issuedAt: now()->toIso8601String(),
        buyerUserId: $buyerUserId,
    ));

    return $admission;
}

function unnamedTicketCompetition(string $eventId, CompetitionStatus $status = CompetitionStatus::Published): Competition
{
    return Competition::factory()->forEvent($eventId)->status($status)->create([
        'slug' => 'main-cup',
        'discipline_id' => Discipline::factory()->teamSize(1)->create()->getKey(),
    ]);
}

function unnamedTicketPageUrl(string $eventId): string
{
    return '/events/event-'.strtolower($eventId).'/tournaments/main-cup';
}

it('offers the buyer of an unnamed ticket to put their name on it, and lets them sign up once they have', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = competitionPublicEvent($brand->id);
    unnamedTicketCompetition($eventId);

    $buyer = User::factory()->create();
    $buyerId = (string) $buyer->getKey();
    $ticket = unnamedTicketBought($brand->id, $eventId, $buyerId);

    $this->actingAs($buyer)
        ->get(unnamedTicketPageUrl($eventId))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.viewer.eligible', false)
            ->where('page.viewer.unnamedTicketId', $ticket->id));

    $this->app->forgetScopedInstances();
    $this->withBrand($brand);

    // The one click: Admission's own route, answered back to the page.
    $this->actingAs($buyer)
        ->from(unnamedTicketPageUrl($eventId))
        ->post("/my/admissions/{$ticket->id}/holder")
        ->assertRedirect(unnamedTicketPageUrl($eventId))
        ->assertSessionHasNoErrors();

    expect($ticket->refresh()->holder_user_id)->toBe($buyerId);

    $this->app->forgetScopedInstances();
    $this->withBrand($brand);
    $team = app(CreateTeam::class)->handle($brand->id, $eventId, 'Endlich', $buyerId);

    $this->actingAs($buyer)
        ->get(unnamedTicketPageUrl($eventId))
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.viewer.eligible', true)
            ->where('page.viewer.unnamedTicketId', null)
            ->where('page.viewer.enterableTeams.0.id', $team->id));
});

it('offers nothing to a viewer who holds a ticket, to one whose bought ticket names somebody else, or for somebody else\'s purchase', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = competitionPublicEvent($brand->id);
    unnamedTicketCompetition($eventId);

    // Holds one and bought another nobody is named on: eligible, no offer.
    $holder = User::factory()->create();
    competitionTicket($eventId, $brand->id, (string) $holder->getKey());
    unnamedTicketBought($brand->id, $eventId, (string) $holder->getKey());

    // Bought one and named a friend on it: nothing of theirs to name.
    $giver = User::factory()->create();
    competitionTicket($eventId, $brand->id, (string) Str::ulid(), (string) $giver->getKey());

    // Somebody else bought the unnamed ticket.
    $bystander = User::factory()->create();
    unnamedTicketBought($brand->id, $eventId, (string) Str::ulid());

    foreach ([[$holder, true], [$giver, false], [$bystander, false]] as [$viewer, $eligible]) {
        $this->app->forgetScopedInstances();
        $this->withBrand($brand);

        $this->actingAs($viewer)
            ->get(unnamedTicketPageUrl($eventId))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('page.viewer.eligible', $eligible)
                ->where('page.viewer.unnamedTicketId', null));
    }
});

it('shows Admission\'s refusal of the click back on the page', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = competitionPublicEvent($brand->id);
    unnamedTicketCompetition($eventId);

    $buyer = User::factory()->create();
    $ticket = unnamedTicketBought($brand->id, $eventId, (string) $buyer->getKey());

    // Somebody was named on it in the meantime: Admission refuses, the page says so.
    $ticket->forceFill(['holder_user_id' => (string) Str::ulid(), 'state' => 'assigned'])->save();

    $this->actingAs($buyer)
        ->from(unnamedTicketPageUrl($eventId))
        ->post("/my/admissions/{$ticket->id}/holder")
        ->assertRedirect(unnamedTicketPageUrl($eventId))
        ->assertSessionHasErrors('holder');
});

it('lists on the join form every event of the brand where the person bought an unnamed ticket and holds none', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);

    $open = competitionPublicEvent($brand->id);
    unnamedTicketCompetition($open);
    $held = competitionPublicEvent($brand->id);
    unnamedTicketCompetition($held);
    $noTournament = competitionPublicEvent($brand->id);
    $over = competitionPublicEvent($brand->id);
    unnamedTicketCompetition($over, CompetitionStatus::Finished);

    $person = User::factory()->create();
    $personId = (string) $person->getKey();

    $offered = unnamedTicketBought($brand->id, $open, $personId);
    unnamedTicketBought($brand->id, $held, $personId);
    competitionTicket($held, $brand->id, $personId);
    unnamedTicketBought($brand->id, $noTournament, $personId);
    unnamedTicketBought($brand->id, $over, $personId);

    // Another brand's event never shows on this brand's form.
    $otherBrand = Brand::factory()->create();
    $this->activateModule('competition', $otherBrand);
    $elsewhere = competitionPublicEvent($otherBrand->id);
    unnamedTicketBought($otherBrand->id, $elsewhere, $personId);
    $this->withBrand($brand);

    $this->actingAs($person)
        ->get('/my/tournaments/join?code=ABCD2345')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('competition/my/Join')
            ->where('code', 'ABCD2345')
            ->has('unnamedTickets', 1)
            ->where('unnamedTickets.0.admissionId', $offered->id)
            ->where('unnamedTickets.0.eventName', 'SXLan '.substr($open, -4)));
});

it('offers nothing on the join form to a person with nothing to name', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = competitionPublicEvent($brand->id);
    unnamedTicketCompetition($eventId);

    $person = User::factory()->create();
    competitionTicket($eventId, $brand->id, (string) $person->getKey());

    $this->actingAs($person)
        ->get('/my/tournaments/join')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('competition/my/Join')
            ->where('unnamedTickets', []));
});
