<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Documents\TicketQr;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionSeat;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Person;
use Konventix\Admission\Tokens\IssueAdmissionToken;
use Konventix\Event\Events\EventConcluded;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\MediaItem;

/**
 * The ticket page (#292 §4.5): one admission on screen for its holder and
 * for the buyer who manages it, with the same scan code the PDF prints.
 */
it('shows the holder their ticket with the banner, the seat and the same code the PDF carries', function (): void {
    $brand = $this->withBrand();
    ticketSigningKey($brand);
    $eventId = (string) Str::ulid();
    $banner = MediaItem::factory()->create(['brand_id' => $brand->id, 'alt_text' => 'The hall']);
    ticketEventSummary($brand, $eventId, ['banner_media_id' => $banner->id]);
    $holder = User::factory()->create();
    Person::query()->updateOrCreate(['id' => $holder->id], ['display_name' => 'Erika Musterfrau', 'username' => 'erika', 'email' => $holder->email]);
    $admission = Admission::factory()->create([
        'event_id' => $eventId,
        'holder_user_id' => $holder->id,
        'state' => AdmissionState::Assigned,
        'role' => 'visitor',
    ]);
    $seat = new AdmissionSeat(['admission_id' => $admission->id, 'booking_id' => (string) Str::ulid(), 'place_ref' => 'A12', 'place_label' => 'A12']);
    $seat->forceFill(['brand_id' => $brand->id])->save();

    $token = app(IssueAdmissionToken::class)->current($admission);

    $this->actingAs($holder)
        ->get('/my/tickets/'.$admission->id)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admission/tickets/Show')
            ->where('id', $admission->id)
            ->where('eventName', 'Kon Fest 2026')
            ->where('eventSlug', 'kon-fest-2026')
            // ADR-0027/0088: the organizer's 10:00–18:00 wall clock as the
            // instants it is in Europe/Berlin (CEST in October), for the
            // browser to word on the event's clock — not a server string.
            ->where('eventStartsAt', '2026-10-16T10:00:00+02:00')
            ->where('eventEndsAt', '2026-10-18T18:00:00+02:00')
            ->where('eventTimezone', 'Europe/Berlin')
            ->missing('eventWhen')
            ->where('venueLabel', 'Halle 3, Musterstadt')
            ->where('bannerUrl', fn (?string $url): bool => is_string($url) && str_contains($url, $banner->path))
            ->where('bannerAlt', 'The hall')
            // The handle, never the name (ADR-0065) — the name is the PDF's.
            ->where('holderUsername', 'erika')
            ->missing('holderName')
            ->where('isHolder', true)
            ->where('isManager', false)
            ->where('checkedIn', false)
            ->where('seat.placeLabel', 'A12')
            ->has('slots')
            // #813: the SVG carries the QR standard's four-module quiet zone
            // itself, so a dark theme around it cannot take the scanner's edge.
            ->where('qrSvg', fn (string $svg): bool => str_starts_with($svg, '<svg') && ! str_contains($svg, '<?xml')
                && $svg === app(TicketQr::class)->svg($token)
                && str_contains($svg, 'translate(4,4)'))
            ->where('doorCode', fn (string $code): bool => preg_match('/^[A-Z0-9]{4}-[A-Z0-9]{4}$/', $code) === 1));

    // Opening the page did not rotate the code (`.ai/rules/tickets.md`).
    expect(app(IssueAdmissionToken::class)->current($admission->fresh()))->toBe($token);
});

it('shows the manager an unclaimed ticket of theirs, and refuses everybody else', function (): void {
    $brand = $this->withBrand();
    ticketSigningKey($brand);
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);
    $manager = User::factory()->create();
    $stranger = User::factory()->create();
    $admission = Admission::factory()->forRegistration((string) Str::ulid())->create([
        'event_id' => $eventId,
        'holder_user_id' => null,
        'buyer_user_id' => $manager->id,
    ]);
    CheckIn::factory()->create(['admission_id' => $admission->id, 'registration_id' => $admission->registration_id]);

    $this->actingAs($manager)
        ->get('/my/tickets/'.$admission->id)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('isManager', true)
            ->where('isHolder', false)
            ->where('holderUsername', null)
            ->where('checkedIn', true)
            ->where('seat', null)
            ->where('registrationId', $admission->registration_id));

    $this->actingAs($stranger)->get('/my/tickets/'.$admission->id)->assertNotFound();

    auth()->logout();
    $this->get('/my/tickets/'.$admission->id)->assertRedirect('/login');
});

it('404s a revoked ticket even for its holder', function (): void {
    $brand = $this->withBrand();
    ticketSigningKey($brand);
    $holder = User::factory()->create();
    $admission = Admission::factory()->revoked()->create(['holder_user_id' => $holder->id]);

    $this->actingAs($holder)->get('/my/tickets/'.$admission->id)->assertNotFound();
});

/**
 * #316: the ticket page offers its own ticket and nothing more, and the
 * registration's combined file belongs to its buyer. A holder the buyer
 * handed one ticket of a larger registration gets no key to the bundle on
 * the page (`registrationId` null) and a 404 on the bundle route, while
 * their own ticket still downloads; the buyer keeps the whole file, and
 * the registration id their page links back through.
 */
it('gives a holder who did not buy only their own ticket, and the buyer the whole registration', function (): void {
    $brand = $this->withBrand();
    ticketSigningKey($brand);
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);
    $buyer = User::factory()->create();
    $holder = User::factory()->create();
    $registrationId = (string) Str::ulid();

    $held = Admission::factory()->forRegistration($registrationId)->create([
        'event_id' => $eventId,
        'buyer_user_id' => $buyer->id,
        'holder_user_id' => $holder->id,
        'state' => AdmissionState::Assigned,
    ]);
    $other = Admission::factory()->forRegistration($registrationId)->create([
        'event_id' => $eventId,
        'buyer_user_id' => $buyer->id,
        'holder_user_id' => null,
    ]);

    $this->actingAs($holder)
        ->get('/my/tickets/'.$held->id)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('isHolder', true)
            ->where('isManager', false)
            ->where('registrationId', null));

    $this->actingAs($holder)->get('/my/registrations/'.$registrationId.'/ticket')->assertNotFound();
    $this->actingAs($holder)->get('/my/admissions/'.$other->id.'/ticket')->assertNotFound();
    $this->actingAs($holder)->get('/my/admissions/'.$held->id.'/ticket')->assertOk();

    $this->actingAs($buyer)
        ->get('/my/tickets/'.$held->id)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('isHolder', false)
            ->where('isManager', true)
            ->where('registrationId', $registrationId));

    $bundle = $this->actingAs($buyer)
        ->get('/my/registrations/'.$registrationId.'/ticket')
        ->assertOk();

    $bytes = (string) $bundle->getContent();

    expect($bundle->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(preg_match_all('/\/Type\s*\/Page(?!s)/', $bytes))->toBe(2);
});

it('shows the ticket image on the page when the event has one, the banner otherwise', function (): void {
    $brand = $this->withBrand();
    ticketSigningKey($brand);
    $eventId = (string) Str::ulid();
    $banner = MediaItem::factory()->create(['brand_id' => $brand->id]);
    $ticketImage = MediaItem::factory()->create(['brand_id' => $brand->id, 'alt_text' => 'The ticket art']);
    $summary = ticketEventSummary($brand, $eventId, ['banner_media_id' => $banner->id, 'ticket_image_media_id' => $ticketImage->id]);
    $holder = User::factory()->create();
    Person::query()->updateOrCreate(['id' => $holder->id], ['display_name' => 'Erika Musterfrau', 'username' => 'erika', 'email' => $holder->email]);
    $admission = Admission::factory()->create([
        'event_id' => $eventId,
        'holder_user_id' => $holder->id,
        'state' => AdmissionState::Assigned,
        'role' => 'visitor',
    ]);

    $this->actingAs($holder)
        ->get('/my/tickets/'.$admission->id)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('bannerUrl', fn (?string $url): bool => is_string($url) && str_contains($url, $ticketImage->path))
            ->where('bannerAlt', 'The ticket art'));

    $summary->forceFill(['ticket_image_media_id' => null])->save();

    $this->actingAs($holder)
        ->get('/my/tickets/'.$admission->id)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('bannerUrl', fn (?string $url): bool => is_string($url) && str_contains($url, $banner->path)));
});

/**
 * #650: the ticket page carries the manager's assign row while nobody holds
 * the ticket — and for nobody else. A closed event (ADR-0092) still sends it,
 * flagged, so the page can say the event is over instead of offering actions.
 */
it('hands the manager of an unassigned ticket the assign row, and a holder or a manager of a held ticket none', function (): void {
    $brand = $this->withBrand();
    ticketSigningKey($brand);
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);
    $manager = User::factory()->create();
    $holder = User::factory()->create();
    $registrationId = (string) Str::ulid();

    $open = Admission::factory()->forRegistration($registrationId)->create([
        'event_id' => $eventId,
        'buyer_user_id' => $manager->id,
        'holder_user_id' => null,
    ]);
    $held = Admission::factory()->forRegistration($registrationId)->create([
        'event_id' => $eventId,
        'buyer_user_id' => $manager->id,
        'holder_user_id' => $holder->id,
        'state' => AdmissionState::Assigned,
    ]);

    $this->actingAs($manager)
        ->get('/my/tickets/'.$open->id)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('isManager', true)
            ->where('assign.registrationId', $registrationId)
            // Only this ticket, not the registration's other one.
            ->where('assign.ticketCount', 1)
            ->has('assign.admissions', 1)
            ->where('assign.admissions.0.id', $open->id)
            ->where('assign.eventClosed', false)
            ->where('assign.holdsOne', false));

    // The manager's own page of a ticket somebody holds: nothing to assign.
    $this->actingAs($manager)
        ->get('/my/tickets/'.$held->id)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('assign', null));

    // Its holder is not the manager.
    $this->actingAs($holder)
        ->get('/my/tickets/'.$held->id)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('isManager', false)->where('assign', null));
});

it('flags the assign row of a closed event so the page offers no action', function (): void {
    $brand = $this->withBrand();
    ticketSigningKey($brand);
    $eventId = (string) Str::ulid();
    ticketEventSummary($brand, $eventId);
    event(new EventConcluded($eventId, $brand->id, '2026-10-20T22:00:00+00:00'));
    $manager = User::factory()->create();
    $admission = Admission::factory()->forRegistration((string) Str::ulid())->create([
        'event_id' => $eventId,
        'buyer_user_id' => $manager->id,
        'holder_user_id' => null,
    ]);

    $this->actingAs($manager)
        ->get('/my/tickets/'.$admission->id)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('assign.eventClosed', true)
            ->where('assign.admissions.0.id', $admission->id));
});
