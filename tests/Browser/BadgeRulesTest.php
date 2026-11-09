<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeRule;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;

/**
 * The console pages the badge rules touch (#759): the ticket page's badge
 * ledger and print notice, the Einlass tab with the A6 editors and the PDF
 * upload, and the label stations tab's warning. A real browser, because these
 * are pages the door staff and the operator use during an event.
 */
beforeEach(function (): void {
    Storage::fake((string) config('filesystems.media_disk', 'media'));

    seedDemoDataOncePerFileForTest($this, registrations: 12, events: 1, brands: 1);
});

it('shows the badge ledger on a ticket and the badge rules tab with the A6 editors and the PDF upload', function (): void {
    $this->actingAs(User::query()->firstWhere('email', 'admin@konventix.test'));

    $event = Event::withoutBrandScope()->where('slug', 'sxlan-2026')->firstOrFail();
    $admission = Admission::withoutBrandScope()
        ->where('event_id', $event->getKey())
        ->whereIn('state', [AdmissionState::Issued, AdmissionState::Assigned])
        ->orderBy('id')
        ->firstOrFail();

    $ticket = browserOpen(browserUrl("/admin/tickets/{$admission->getKey()}", 'admin.localhost'));
    $ticket->assertSee('Badges and labels')
        ->assertSee('No badge or label has been issued for this ticket yet.')
        ->assertNoJavaScriptErrors();

    $rules = browserOpen(browserUrl("/admin/events/{$event->getKey()}/entrance/badge-rules", 'admin.localhost'));
    $rules->assertSee('Badges and labels')
        ->assertSee('A6 badge PDF')
        ->assertSee('Upload PDF')
        ->assertSee('A6 badge for crew')
        ->assertNoJavaScriptErrors();
});

it('warns on the label stations tab when the brand rules give no label', function (): void {
    $this->actingAs(User::query()->firstWhere('email', 'admin@konventix.test'));

    $event = Event::withoutBrandScope()->where('slug', 'sxlan-2026')->firstOrFail();
    $url = browserUrl("/admin/events/{$event->getKey()}/entrance/label-stations", 'admin.localhost');

    browserOpen($url)->assertDontSee('these stations print nothing at check-in')->assertNoJavaScriptErrors();

    $rule = new BadgeRule(['rule_key' => 'brand', 'scope' => 'brand', 'label_enabled' => false]);
    $rule->forceFill(['brand_id' => $event->brand_id])->save();

    browserOpen($url)->assertSee('these stations print nothing at check-in')->assertNoJavaScriptErrors();
});
