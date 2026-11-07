<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Identity\Models\User;

/**
 * Refunding in the console (#754): the operator opens a paid order, refunds
 * it through the dialog and sees the credit note on the order.
 */
beforeEach(function (): void {
    Storage::fake((string) config('filesystems.media_disk', 'media'));

    seedDemoDataOncePerFileForTest($this, registrations: 12, events: 1, brands: 1);
});

it('refunds a paid order through the dialog and shows the credit note', function (): void {
    $this->actingAs(User::query()->firstWhere('email', 'admin@konventix.test'));

    // A paid order the invoice of which exists: that is what a refund
    // credits ("Where an invoice exists it is credited").
    $order = Order::withoutBrandScope()
        ->where('status', OrderStatus::Paid)
        ->where('total_gross', '>', 0)
        ->whereIn('id', Invoice::withoutBrandScope()->select('order_id'))
        ->whereNotIn('id', CreditNote::withoutBrandScope()->select('order_id'))
        ->orderBy('id')
        ->firstOrFail();

    $page = browserOpen(browserUrl("/admin/orders/{$order->getKey()}", 'admin.localhost'));

    $page->assertCount('[aria-label^="Download credit note"]', 0);
    browserPress($page, 'Refund order');

    // The dialog refuses a refund with no reason.
    $page->assertSee('Send money back through the account that took it.')
        ->select('refund-reason', 'goodwill')
        ->fill('refund-note', 'Refunded from the browser test.');
    $page->page()->getByRole('button', ['name' => 'Refund €'.$order->total_gross])->click();

    $page->assertCount('[aria-label^="Download credit note"]', 1)
        ->assertNoJavaScriptErrors();

    expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
        ->and(CreditNote::withoutBrandScope()->where('order_id', $order->getKey())->count())->toBe(1);
});
