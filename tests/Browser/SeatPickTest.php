<?php

declare(strict_types=1);

use Konventix\Resources\Enums\ClaimState;

/**
 * Picking a seat (#754): a registrant with a seat claim opens the picker,
 * chooses a free place and saves it.
 *
 * The plan is an image to point at, so the test uses the list of places the
 * Accessibility toggle reveals: the same buttons a keyboard user gets. The
 * world is the resources module's own (`seatPickScene()` in
 * app-modules/resources/tests/Helpers.php), because the demo hall is full.
 */
it('chooses a seat and saves it', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('resources', $brand);
    $scene = seatPickScene($brand, places: 3);
    $this->actingAs($scene['user']);

    $page = browserOpen(browserUrl("/my/registrations/{$scene['registrationId']}/seat"));

    $page->assertSee('Choose your seat')
        ->assertSee('No place selected.');
    browserPress($page, 'Accessibility');
    $page->page()->locator('button[aria-pressed="false"][aria-disabled="false"]')->first()->click();
    $page->assertDontSee('No place selected.');
    browserPress($page, 'Save my seat');

    // Once the seat is mine, every other free place is one I could swap to.
    $page->assertSee('Free, swaps')
        ->assertNoJavaScriptErrors();

    expect($scene['claim']->refresh()->state)->toBe(ClaimState::Placed);
});
