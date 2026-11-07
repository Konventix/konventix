<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * Buying and paying (#754): a member puts something in the cart in the shop,
 * confirms the order, goes through the local hosted checkout and finds the
 * order paid under "my orders".
 *
 * The local checkout (`LocalHostedCheckoutAdapter`, `local` and `testing`
 * only) starts a payment and sends the buyer to "my orders" without a PSP,
 * so there is no payment page to click through and nothing to tell the app
 * the money arrived. That last step is the PSP's webhook in production, and
 * here the test makes the call the webhook controller makes
 * (`RecordPaymentSuccess`).
 */
beforeEach(function (): void {
    Storage::fake((string) config('filesystems.media_disk', 'media'));

    seedDemoDataOncePerFileForTest($this, registrations: 12, events: 1, brands: 1);

    $this->brand = Brand::query()->firstWhere('slug', 'sxlan');
    $this->withBrand($this->brand);

    // The demo brand has not set up a way to pay; without one the cart
    // cannot be checked out.
    SettlementAccount::factory()->create([
        'provider' => SettlementAccount::PROVIDER_NULL,
        'label' => 'Test checkout',
    ]);

    $this->buyer = User::factory()->create();
    $this->actingAs($this->buyer);
});

it('buys a lanyard, pays through the local checkout and finds the order paid under my orders', function (): void {
    $page = browserOpen(browserUrl('/shop', 'sxlan.localhost'));

    $page->click('Lanyard');
    $page->assertSee('Collected at the organiser');
    browserPress($page, 'Add to cart');

    browserFollow($page, 'Cart, 1 item');
    $page->assertSee('Your cart')
        ->assertSee('Payment method: Test checkout (no PSP)');
    browserPress($page, 'Continue');

    $page->assertSee('Confirm your order');
    browserTick($page, 'I have read and accept the Terms of Participation and Photo Consent.');
    browserPress($page, 'Order with obligation to pay');

    // The local checkout hands the buyer straight to "my orders", where the
    // order waits for its payment.
    $page->assertPathIs('/my/orders')
        ->assertSee('Lanyard')
        ->assertDontSee('Paid');

    // The PSP's webhook, as the controller handles it.
    $payment = Payment::withoutBrandScope()
        ->whereIn('order_id', Order::withoutBrandScope()->where('payer_user_id', $this->buyer->getKey())->select('id'))
        ->sole();
    app(RecordPaymentSuccess::class)->handle($payment);

    $page->refresh()
        ->assertSee('Lanyard')
        ->assertSee('Paid')
        ->assertNoJavaScriptErrors();
});
