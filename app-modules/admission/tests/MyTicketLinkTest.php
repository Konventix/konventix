<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Models\Admission;
use Konventix\Event\Events\EventHubLayoutChanged;
use Konventix\Identity\Models\User;

/**
 * #341: the operator decided 2026-09-24, confirmed twice, that no ticket
 * card — and no QR — sits on the live hub at all; a plain link to the
 * ticket page takes its place (`Hub\MyTicketLink`, registered as a
 * Platform `HubLink` at boot, key `admission.my-ticket-link`, D-HUB-05).
 * `Hub\MyTicketCard` and `Data\MyTicketCardData` are gone with them, and so
 * is the hub's own `IssueAdmissionToken::current()` call: opening `/live`
 * no longer mints an entrance token (#310's hub half — the ticket page
 * itself still does, on its own request).
 */
it('shows no QR on the live hub for an admitted person', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);
    $holder = ticketPerson();
    $admission = Admission::factory()->create(['event_id' => $eventId, 'holder_user_id' => $holder->id]);
    $user = User::factory()->create(['id' => $holder->id]);

    // No `ticketSigningKey($brand)` here, on purpose: if the hub still
    // minted a token behind the scenes this render would throw ("run
    // admission:rotate-signing-key first"), not merely show a QR — the
    // absence of a key is what proves the minting is gone.
    event(hubAdmitted($brand->id, $user->id, $eventId, admissionId: $admission->id));

    $this->actingAs($user)->get('/live')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('platform/live/Hub')
            ->where('hub.cards', fn (Collection $cards): bool => $cards->doesntContain(fn (array $card): bool => $card['key'] === 'admission.my-ticket')
                && $cards->every(fn (array $card): bool => ! str_contains(json_encode($card), 'qrSvg'))));
});

it('offers a link to the ticket page on the hub', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);
    $holder = ticketPerson();
    $admission = Admission::factory()->create(['event_id' => $eventId, 'holder_user_id' => $holder->id]);
    $user = User::factory()->create(['id' => $holder->id]);

    event(hubAdmitted($brand->id, $user->id, $eventId, admissionId: $admission->id));

    $this->actingAs($user)->get('/live')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('platform/live/Hub')
            ->where('hub.links', fn (Collection $links): bool => $links->contains(
                fn (array $link): bool => $link['key'] === 'admission.my-ticket-link'
                    && $link['label'] === 'My ticket'
                    && $link['url'] === '/my/tickets/'.$admission->id
            )));
});

/**
 * The link points at a signed entrance credential's page out of an
 * admission id that reached it through a projection in another module.
 * Brand scope alone is not enough: a hub-access row naming an admission of
 * somebody else's — a bad write, a stale mirror, a botched replay — would
 * otherwise have this link handing the viewer a stranger's ticket page.
 * `MyTicketLink` asks for the viewer's own admission and answers `null`
 * when it finds none, and `HubPage` (`:82-84`) treats that the ordinary
 * way a `HubLink` withdraws itself — no exception, no dropped-card log
 * line, the rest of the row renders. Mirrors the deleted `MyTicketCardTest`
 * ("drops the ticket card instead of issuing a stranger's credential").
 */
it('withdraws the ticket link when the active event names an admission the viewer does not hold', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);
    $stranger = ticketPerson();
    $admission = Admission::factory()->create(['event_id' => $eventId, 'holder_user_id' => $stranger->id]);
    $viewer = User::factory()->create();

    // A hub-access row for the viewer that names somebody else's admission.
    event(hubAdmitted($brand->id, $viewer->id, $eventId, admissionId: $admission->id));

    $this->actingAs($viewer)->get('/live')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('platform/live/Hub')
            ->where('hub.links', fn (Collection $links): bool => $links->doesntContain(fn (array $link): bool => $link['key'] === 'admission.my-ticket-link')));
});

/**
 * An operator composed this event's layout before #341 shipped: the saved
 * list still names the deleted `admission.my-ticket` card key. `HubPage::
 * orderedKeys()` drops any key no contribution registers any more (see
 * `HubPageTest`'s "stale key, ignored" case for the generic mechanism) —
 * this pins that the real, non-isolated registry survives the one key
 * every brand's saved layout is guaranteed to carry from before this
 * release.
 */
it('renders a saved hub layout that still lists admission.my-ticket', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);
    $holder = ticketPerson();
    $admission = Admission::factory()->create(['event_id' => $eventId, 'holder_user_id' => $holder->id]);
    $user = User::factory()->create(['id' => $holder->id]);

    event(hubAdmitted($brand->id, $user->id, $eventId, admissionId: $admission->id));
    event(new EventHubLayoutChanged($eventId, $brand->id, [
        ['key' => 'admission.my-ticket', 'visible' => true],
    ], false));

    $this->actingAs($user)->get('/live')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('platform/live/Hub')
            ->where('hub.links', fn (Collection $links): bool => $links->contains(
                fn (array $link): bool => $link['key'] === 'admission.my-ticket-link'
            )));
});
