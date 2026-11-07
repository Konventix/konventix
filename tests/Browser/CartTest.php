<?php

declare(strict_types=1);

use Konventix\Commerce\Models\Cart;
use Konventix\Identity\Models\User;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Models\RegistrationType;
use Pest\Browser\Api\AwaitableWebpage;

/**
 * The cart's two time-shaped promises (#754): a line taken out can be put
 * back, and the hold on what is in the cart runs out.
 *
 * Both need a registration in the cart. A shop product's line is simply
 * deleted; only a registration line is soft-removed (`RemoveCartLine`),
 * because the registration and its hold sit behind it.
 */
function cartWithWeekendTicket(): AwaitableWebpage
{
    test()->withBrand();

    $type = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->confirmationGate(ConfirmationGate::OnSubmit)
        ->priced(unitAmountNet: '30.00')
        ->create(['name' => 'Weekend ticket']);

    test()->actingAs(User::factory()->create());

    // An instant registration is paid in the cart, so submitting the form
    // is how it gets there.
    $page = browserOpen(browserUrl("/events/{$type->event_id}/register/{$type->id}"));
    $page->fill('billingRecipientName', 'Ada Lovelace')
        ->fill('billingEmail', 'ada@example.test');
    browserPress($page, 'Submit registration');

    return $page->assertPathIs('/cart')
        ->assertSee('Weekend ticket')
        ->assertSee('Reserved for you for');
}

it('takes a registration out of the cart and puts it back with the undo', function (): void {
    $page = cartWithWeekendTicket();

    browserPress($page, 'Remove Weekend ticket from your cart');

    $page->assertSee('Removed from your cart — you can still put it back.')
        ->assertSee('Your cart is empty.');

    browserPress($page, 'Put Weekend ticket back in your cart');

    $page->assertDontSee('Removed from your cart')
        ->assertDontSee('Your cart is empty.')
        ->assertSee('Reserved for you for')
        ->assertNoJavaScriptErrors();
});

it('warns when the hold is nearly over and says so once it has run out', function (): void {
    $page = cartWithWeekendTicket();

    // The hold is twenty minutes. Shorten it rather than wait: the page is
    // told the deadline, it does not count on its own.
    $cart = Cart::withoutBrandScope()->where('payer_user_id', auth()->id())->sole();
    $cart->forceFill(['expires_at' => now()->addSeconds(90)])->save();

    $page->refresh()
        ->assertSee('Your cart expires in less than 2 minutes.');

    // Two seconds out: by the time the page has loaded the clock on it has
    // run down, or soon does, and it turns to the explanation either way.
    $cart->forceFill(['expires_at' => now()->addSeconds(2)])->save();

    $page->refresh()
        ->assertSee('Your reservation has expired.')
        ->assertNoJavaScriptErrors();
});
