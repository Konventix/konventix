<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Support\TicketReference;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;

/**
 * The console check-in desk (#754): for a door device that is down or a code
 * that will not scan. The operator types a ticket reference, presses Enter,
 * confirms the dialog the ticket opens, and sees the guest checked in.
 */
beforeEach(function (): void {
    Storage::fake((string) config('filesystems.media_disk', 'media'));

    seedDemoDataOncePerFileForTest($this, registrations: 12, events: 1, brands: 1);
});

it('checks a guest in by ticket reference at the console desk', function (): void {
    $this->actingAs(User::query()->firstWhere('email', 'admin@konventix.test'));

    // The running event: the desk only checks in on an event day.
    $event = Event::withoutBrandScope()->where('slug', 'sxlan-2026')->firstOrFail();
    $admission = Admission::withoutBrandScope()
        ->where('event_id', $event->getKey())
        ->whereIn('state', [AdmissionState::Issued, AdmissionState::Assigned])
        ->whereNotIn('id', CheckIn::withoutBrandScope()->whereNotNull('admission_id')->select('admission_id'))
        ->orderBy('id')
        ->firstOrFail();
    $reference = TicketReference::of($admission->getKey());

    $page = browserOpen(browserUrl("/admin/events/{$event->getKey()}/entrance/check-in", 'admin.localhost'));

    $page->assertSee('Scan a ticket');
    $field = $page->page()->getByLabel('Scan a ticket');
    $field->fill($reference);
    $field->press('Enter');

    // The ticket is looked up: the list narrows to it, with its Check in
    // button, which opens the dialog that records the check-in.
    $page->assertSee('Showing 1–1 of 1 tickets');
    browserPress($page, 'Check in');
    $page->assertSee("Check in ticket {$reference}");
    browserPress($page, 'Check in');

    // The dialog closes and the row no longer says "Not yet".
    $page->assertDontSee("Check in ticket {$reference}")
        ->assertDontSee('Not yet')
        ->assertNoJavaScriptErrors();

    expect(CheckIn::withoutBrandScope()->where('admission_id', $admission->getKey())->exists())->toBeTrue();
});
