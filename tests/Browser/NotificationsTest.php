<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\InboxNotification;

/**
 * The notification inbox (#754): a member reads one notification and files
 * another away, and the page follows each click.
 */
it('marks a notification read and archives another', function (): void {
    $brand = $this->withBrand();
    $user = User::factory()->create();
    $this->actingAs($user);

    foreach (['Your seat is ready', 'Hall B doors open late'] as $title) {
        InboxNotification::factory()->create([
            'brand_id' => $brand->getKey(),
            'recipient_id' => (string) $user->getKey(),
            'title' => $title,
        ]);
    }

    $page = browserOpen(browserUrl('/notifications'));

    $page->assertSee('Your seat is ready')
        ->assertSee('Hall B doors open late');

    browserPress($page, 'Mark “Your seat is ready” as read');

    // Read: the button that marked it goes, the notification stays.
    $page->assertMissing('[aria-label="Mark “Your seat is ready” as read"]')
        ->assertPresent('[aria-label="Mark “Hall B doors open late” as read"]')
        ->assertSee('Your seat is ready');

    browserPress($page, 'Archive “Hall B doors open late”');

    // Gone from the inbox (a toast may still name it, so look for its row).
    $page->assertMissing('[aria-label="Archive “Hall B doors open late”"]')
        ->assertSee('Your seat is ready');

    // It moved to the archive rather than vanishing.
    $page->page()->getByText('Archive (1)', true)->click();
    $page->assertSee('Hall B doors open late')
        ->assertNoJavaScriptErrors();
});
