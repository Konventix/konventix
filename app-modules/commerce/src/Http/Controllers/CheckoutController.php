<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Commerce\Actions\StartOrderPayment;
use Konventix\Commerce\Cart\ProductPageUrls;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\CheckoutAccountData;
use Konventix\Commerce\Data\MyOrderLineData;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\TaxTreatment;
use Konventix\Commerce\Events\CheckoutConsentGiven;
use Konventix\Commerce\Http\Controllers\Concerns\ChoosesSettlementAccount;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Queries\MyCartQuery;
use Konventix\Commerce\Queries\MyOrderPaymentsQuery;
use Konventix\Commerce\Queries\MyOrderQuery;
use Konventix\Commerce\Queries\MyRegistrationOrderQuery;
use Konventix\Commerce\Queries\OthersRegistrationOrdersQuery;
use Konventix\Commerce\Settlement\CheckoutConsentSlots;
use Konventix\Commerce\Settlement\CheckoutRedirect;
use Konventix\Commerce\Settlement\DefaultPaymentMethod;
use Konventix\Commerce\Settlement\InvoiceRoute;
use Konventix\Commerce\Settlement\OfferedSettlementAccounts;
use Konventix\Commerce\Settlement\PayLink;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Checkout for `instant` settlement (ADR-0039), addressed by the
 * registration the order settles — the one identifier the payer's flow
 * already carries, and the only coupling Registration needs (a ULID, never
 * a model, ADR-0006).
 *
 * The ULID addresses the order; it does not authorize it (GitLab #185).
 * It travels in mails, browser history and forwarded links, and the page
 * names an amount, a payment status and — since ADR-0057 — the reason
 * somebody's money was taken back. The order's own payer, or 404, exactly
 * as `showOrder()` has answered on `/pay/order/{order}` since GitLab #5.
 *
 * Behind `auth` since #2 — the page takes the payer's declaration on the
 * AGB and the Widerrufsbelehrung, and a Consent record needs a subject. See
 * the route file for why that is a change of kind, not just of gate.
 *
 * The page never decides payment truth: it *displays* whatever state the
 * webhook has written, including on return from the PSP — a payer can pay
 * and never return, or return before an async method settles.
 *
 * Since GitLab #5 the same controller also serves the *order*-addressed
 * pair, `showOrder()`/`startOrder()` on `/pay/order/{order}`: the way back
 * for a cart order (ADR-0047) whose payment failed. Order-scoped rather
 * than cart-scoped on purpose (review 6 findings 1, 2 and 4) — a payer who
 * kept shopping after an abandoned checkout has two carts, and a link that
 * named a cart would show, and check out, the wrong one. Naming the order
 * cannot be ambiguous, needs nothing from the cart page, and never touches
 * the reservation the first placement fixed.
 *
 * Dispatcher-only since the ADR-0015 conversion: every order, payment and
 * cart this controller reads comes from a payer-scoped Query, so "the
 * order's own payer, or 404" is the Queries' row rule rather than a check
 * here (`MyOrderQuery`, `MyRegistrationOrderQuery`), and starting the
 * chosen provider's settlement is the `StartOrderPayment` Action.
 *
 * #619: a pending cart order every line of which lists invoice, and that
 * holds no invoice yet, offers invoice on its pay page beside the accounts
 * (`OfferedSettlementAccounts::offersInvoiceForOrder()`); step one then
 * takes the full billing address, which waits in the session for the start.
 * Such a page always has a step one — the address is asked there. An order
 * paid by invoice is off the clock (ADR-0081 point 2): its pay page stays
 * open for paying the Rechnung online.
 */
class CheckoutController
{
    use ChoosesSettlementAccount;

    /** The session scope both addressed pairs record their choice under. */
    private const string CHOICE_SCOPE = 'order';

    public function __construct(
        private readonly SettlementAdapterRegistry $registry,
        private readonly CheckoutConsentSlots $consentSlots,
        private readonly PaymentWindow $paymentWindow,
        private readonly PayLink $payLink,
        private readonly OfferedSettlementAccounts $offered,
        private readonly DefaultPaymentMethod $defaults,
    ) {}

    public function show(Request $request, ActionDispatcher $dispatcher, string $registration): Response|RedirectResponse
    {
        $order = $this->orderFor($dispatcher, $registration);

        // #210: an `instant` settlement became a cart line
        // rather than an order (ADR-0080) and this page has
        // nothing to show. Handed on before the consent gate below: the cart
        // is where the payer is going, and `CartController` runs the same
        // gate there — gating a page we are leaving would only send them to
        // the policy and back to a dead end.
        if ($order === null) {
            return $this->cartHandoff($dispatcher, $registration);
        }

        // GitLab #185: `orderFor()` returned this payer's own order only —
        // the ULID is an address, not a key.
        $redirect = $this->consentRedirect(
            $request,
            // The brand-wide question, deliberately: nothing legal is shown
            // on step one, and the only thing read off the contribution here
            // is whether this payer owes agreement to a contract text before
            // any purchase at all (#205).
            $this->consentSlots->contributions(),
            route('commerce.pay.show', ['registration' => $registration], absolute: false),
        );

        if ($redirect !== null) {
            return $redirect;
        }

        // Step one is also where the choice is *un*made (D-CPL-07): coming
        // back here clears the provider, and with it any acceptance the
        // confirmation step had collected against it.
        $this->forgetCheckoutChoice($request, $order);

        $latestPayment = $this->latestPaymentFor($dispatcher, $order);

        $hold = $this->holdFor($order);
        // Resolved once and used twice — by the refusal and by the prop
        // below (re-review N5).
        $deadlineReversal = $this->payLink->deadlineReversalFor($order);
        $refusal = $this->refusalReason($dispatcher, $order, $hold, deadlineReversal: $deadlineReversal);

        $accounts = $this->offeredAccounts($order);
        $invoiceOffered = $this->offered->offersInvoiceForOrder($order);

        // A brand with one account has no choice to make, so there is no
        // step one for it: the payer lands straight on the confirmation with
        // that provider already resolved (D-CPL-07). Only while the order is
        // actually payable — a refusal is a sentence this page shows, and
        // skipping past it would hide it — and never beside an invoice, whose
        // address step one asks for (#619).
        if ($refusal === null && $accounts->count() === 1 && ! $invoiceOffered) {
            $this->rememberAccountId($request, self::CHOICE_SCOPE, (string) $order->getKey(), (string) $accounts->first()->getKey());

            return redirect()->route('commerce.pay.confirm', ['registration' => $registration]);
        }

        return Inertia::render('pay/Show', [
            'registrationId' => $registration,
            'order' => [
                'id' => $order->id,
                'status' => $order->status->value,
                'currency' => $order->currency,
                // #244: an order carries the treatment settlement
                // resolved for it, and under the §19 election there is no
                // VAT in this total at all — the label says so instead of
                // claiming one. The snapshot, never `total_tax === '0.00'`.
                'smallBusinessScheme' => $order->tax_treatment === TaxTreatment::SmallBusiness,
                'totalNet' => $order->total_net,
                'totalTax' => $order->total_tax,
                'totalGross' => $order->total_gross,
                'lines' => self::lineProps($order),
            ],
            'accounts' => $this->choiceListOf($order, $accounts, $invoiceOffered),
            // ADR-0091 point 3: the radio step one ticks in advance.
            'defaultChoice' => $this->defaultChoiceOf($order, $accounts, $invoiceOffered),
            'paymentStatus' => $latestPayment?->status->value,
            // #131, whole-branch review finding 2: the payment window this
            // order really has — sixty minutes from placement on a brand
            // that offers a hosted checkout, null on one that settles by
            // bank transfer. Said out loud here because
            // `ExpireRegistrationOrders` acts on it; a page that invited a
            // payment it was about to orphan was the defect.
            'holdUntil' => $hold?->toIso8601String(),
            'payable' => $refusal === null,
            'refusalReason' => $refusal,
            // ADR-0057 point 4: the day the money is owed back by, so a
            // reversed order reads as "owed again until …" rather than as an
            // ordinary unpaid one. Null for every other status.
            'repayDueOn' => $deadlineReversal?->repay_due_on?->toDateString(),
            ...$this->paymentWindow->deferredSettlementProps($order),
        ]);
    }

    /**
     * Step one's submit: the payer picked a provider (ADR-0066 §6.3).
     *
     * It is not a declaration of anything — no text has been shown yet — so
     * nothing is recorded and nothing is emitted. The choice is held for the
     * confirmation step, which is where the texts that depend on it are
     * resolved and where the one accept control lives.
     */
    public function choose(Request $request, ActionDispatcher $dispatcher, string $registration): SymfonyResponse
    {
        $order = $this->orderFor($dispatcher, $registration);

        if ($order === null) {
            return $this->cartHandoff($dispatcher, $registration);
        }

        $this->chooseAccountFor($request, $order);

        return redirect()->route('commerce.pay.confirm', ['registration' => $registration]);
    }

    /**
     * Step two: the texts this purchase is actually under, through the
     * provider chosen in step one, and the one control that accepts them
     * (ADR-0066 §6.3, D-CPL-07).
     */
    public function confirm(Request $request, ActionDispatcher $dispatcher, string $registration): Response|RedirectResponse
    {
        $order = $this->orderFor($dispatcher, $registration);

        if ($order === null) {
            return $this->cartHandoff($dispatcher, $registration);
        }

        $redirect = $this->consentRedirect(
            $request,
            $this->consentSlots->contributions(),
            route('commerce.pay.confirm', ['registration' => $registration], absolute: false),
        );

        if ($redirect !== null) {
            return $redirect;
        }

        $accounts = $this->offeredAccounts($order);
        $choice = $this->confirmedChoiceFor($request, $order, $accounts);

        // No provider chosen (a direct link, a cleared session), or one that
        // is no longer offered: back to step one, where the choice is made.
        // Also back there when the order cannot be paid at all, because that
        // is the page that says why.
        if ($choice === null || $this->refusalReason($dispatcher, $order, $this->holdFor($order)) !== null) {
            return redirect()->route('commerce.pay.show', ['registration' => $registration]);
        }

        $single = $this->hasNoStepOne($order, $accounts);

        return Inertia::render('pay/Confirm', [
            ...$this->confirmationProps($dispatcher, $order, $choice, single: $single),
            'startUrl' => route('commerce.pay.start', ['registration' => $registration], absolute: false),
            'backUrl' => $single
                ? null
                : route('commerce.pay.show', ['registration' => $registration], absolute: false),
        ]);
    }

    public function start(Request $request, ActionDispatcher $dispatcher, string $registration): SymfonyResponse
    {
        $order = $this->orderFor($dispatcher, $registration);

        // #210, as in `show()`: no order means the money is waiting in the
        // cart, and the checkout that settles it starts there. A registration
        // whose order is somebody else's is a 404 first (GitLab #185): a
        // stranger may not start a payment on this order, and must not learn
        // from the answer whether it exists.
        if ($order === null) {
            return $this->cartHandoff($dispatcher, $registration);
        }

        // GitLab #205: `show()` above is the gate a payer normally meets;
        // this is the one that holds when the version was published between
        // the render and the submit. Checked before validation, and the
        // remembered intent is this order's own confirmation page rather
        // than the POST — see `CartController::checkout()` for the same two
        // reasons.
        $redirect = $this->consentRedirect(
            $request,
            $this->consentSlots->contributions(),
            route('commerce.pay.confirm', ['registration' => $registration], absolute: false),
        );

        if ($redirect !== null) {
            return $redirect;
        }

        // Computed once and handed to `refusalReason()` below (review N5):
        // this method also needs the answer for its own hard 409, and
        // asking `Payment::…->exists()` twice per request cost one for
        // nothing.
        $paymentSucceeded = $this->paymentSucceededFor($dispatcher, $order);

        // Every refusal is settled before validation (review 6 parked nit
        // B): a POST against an order whose window has lapsed has to answer
        // with that fact, not with an `accept_terms` error about a form the
        // page no longer shows.
        $refusal = $this->refusalReason($dispatcher, $order, $this->holdFor($order), $paymentSucceeded);

        // ADR-0057 point 3: a reversal revives the receivable — the sale
        // stands and the amount is owed again, and `RecordPaymentSuccess`
        // settles a `payment_reversed` order exactly as it settles a pending
        // one. The pay link the payer's reversal mail carries ends here, so
        // refusing this status would make that link a 409.
        abort_unless(
            in_array($order->status, [OrderStatus::Pending, OrderStatus::PaymentReversed], true),
            409,
            'This order is not payable.',
        );
        // GitLab #5: a *succeeded* payment is what closes this page, not a
        // payment attempt. An order whose last attempt is `failed` or
        // `expired` is still pending and still holds what it reserved, so
        // this page takes another attempt for as long as the window lasts —
        // no new cart, no new order, one more `Payment` row per attempt
        // (`payments_provider_external_id_unique` is per provider session and
        // is untouched by that: each attempt gets its own).
        abort_if($paymentSucceeded, 409, 'This order is already settled.');

        // Only the window refusal can still be standing here, and it is a
        // sentence on the form rather than a 409 for the same reason
        // `startOrder()` gives: this order is linked from a mail, and a
        // payer who arrives a minute after the deadline deserves to read
        // why instead of meeting an error page (#131, finding 2).
        if ($refusal !== null) {
            throw ValidationException::withMessages(['account' => $refusal]);
        }

        // The provider the confirmation step actually rendered its list
        // against (D-CPL-07). Without one there is nothing this POST could
        // be a declaration about, and the payer goes back to choose.
        $choice = $this->startingChoiceFor($request, $order);

        // Nothing usable on record: an account that is unknown, not offered,
        // another brand's, or a choice this session never made. All of them
        // are refused the same way any other rejected form field is — a
        // redirect back with an error on `account`, which lands the payer on
        // the page that can fix it.
        if ($choice === null) {
            throw ValidationException::withMessages([
                'account' => __('Choose one of the offered payment options.'),
            ]);
        }

        // Resolved with that provider, so `declarationRequired` and the
        // versions `RecordCheckoutConsent` will write are the ones the
        // confirmation step showed.
        $context = $this->bindingContextForOrder($order, self::providerOf($choice));
        $consentSlots = $this->consentSlots->contributions($context);

        $this->validateDeclaration($request, $consentSlots, self::keyOf($choice));

        $this->emitConsent($request, $order, $context, $consentSlots);

        // Hosted or deferred (ADR-0071 point 1): both answer where the
        // payer goes next, and both land them on the order's own page in
        // the end — a hosted provider after its own page, a deferred one and
        // the invoice (#619) at once.
        /** @var CheckoutRedirect $checkout */
        $checkout = $dispatcher->dispatch(StartOrderPayment::class, $order, $choice, $this->invoicePartyFor($request, $order, $choice));

        // The choice has done its work. A payer who comes back for another
        // attempt chooses again and is shown the list again — which is the
        // whole point of clearing it (D-CPL-07).
        $this->forgetCheckoutChoice($request, $order);

        // A hard redirect out of the SPA to the provider's hosted page.
        return Inertia::location($checkout->url);
    }

    /**
     * The order-addressed pay page (GitLab #5): the way back to an order
     * whose payment failed, for a cart order that has no registration ULID
     * to be addressed by.
     *
     * Unlike `show()`, knowing the id is not what authorizes this — an
     * order id travels in mails and browser history, and a cart order's
     * page names what someone bought. The order's own buyer, or 404.
     */
    public function showOrder(Request $request, ActionDispatcher $dispatcher, string $order): Response|RedirectResponse
    {
        $model = $this->payableOrderFor($dispatcher, $order);

        $ownPage = $this->registrationPageFor($model);

        if ($ownPage !== null) {
            return $ownPage;
        }

        $redirect = $this->consentRedirect(
            $request,
            $this->consentSlots->contributions(),
            route('commerce.pay.order.show', ['order' => $model->getKey()], absolute: false),
        );

        if ($redirect !== null) {
            return $redirect;
        }

        // Step one clears the choice, exactly as `show()` does.
        $this->forgetCheckoutChoice($request, $model);

        $latestPayment = $this->latestPaymentFor($dispatcher, $model);
        $hold = $this->holdFor($model);
        // Once per render (review 6 parked nit C): the answer carries a
        // `Payment::exists()` query, and asking it twice cost one for
        // nothing.
        $deadlineReversal = $this->payLink->deadlineReversalFor($model);
        $refusal = $this->refusalReason($dispatcher, $model, $hold, deadlineReversal: $deadlineReversal);

        $accounts = $this->offeredAccounts($model);
        $invoiceOffered = $this->offered->offersInvoiceForOrder($model);

        // One account, nothing to choose: straight to the confirmation with
        // it already resolved (D-CPL-07) — unless invoice stands beside it
        // and needs its address (#619).
        if ($refusal === null && $accounts->count() === 1 && ! $invoiceOffered) {
            $this->rememberAccountId($request, self::CHOICE_SCOPE, (string) $model->getKey(), (string) $accounts->first()->getKey());

            return redirect()->route('commerce.pay.order.confirm', ['order' => $model->getKey()]);
        }

        return Inertia::render('pay/Order', [
            'order' => [
                'id' => $model->getKey(),
                'status' => $model->status->value,
                'currency' => $model->currency,
                // #244: an order carries the treatment settlement
                // resolved for it, and under the §19 election there is no
                // VAT in this total at all — the label says so instead of
                // claiming one. The snapshot, never `total_tax === '0.00'`.
                'smallBusinessScheme' => $model->tax_treatment === TaxTreatment::SmallBusiness,
                'totalNet' => $model->total_net,
                'totalTax' => $model->total_tax,
                'totalGross' => $model->total_gross,
                'lines' => self::lineProps($model),
            ],
            'accounts' => $this->choiceListOf($model, $accounts, $invoiceOffered),
            'defaultChoice' => $this->defaultChoiceOf($model, $accounts, $invoiceOffered),
            'paymentStatus' => $latestPayment?->status->value,
            // The deadline the *first* placement fixed, never renewed by a
            // retry (review 6 finding 3) — null once it has passed, and the
            // page then says the reservation is gone rather than offering a
            // button that cannot help.
            'holdUntil' => $hold?->toIso8601String(),
            // ADR-0057 point 4, GitLab #186: a reversed cart order is
            // payable past its hold, so the deadline that matters to the
            // payer is no longer the reservation but the day the money is
            // owed back by.
            'repayDueOn' => $deadlineReversal?->repay_due_on?->toDateString(),
            'payable' => $refusal === null,
            'refusalReason' => $refusal,
            ...$this->paymentWindow->deferredSettlementProps($model),
        ]);
    }

    /**
     * Step one's submit for the order-addressed pair (ADR-0066 §6.3).
     */
    public function chooseOrder(Request $request, ActionDispatcher $dispatcher, string $order): SymfonyResponse
    {
        $model = $this->payableOrderFor($dispatcher, $order);

        $ownPage = $this->registrationPageFor($model);

        if ($ownPage !== null) {
            return $ownPage;
        }

        $this->chooseAccountFor($request, $model);

        return redirect()->route('commerce.pay.order.confirm', ['order' => $model->getKey()]);
    }

    /**
     * Step two for the order-addressed pair.
     */
    public function confirmOrder(Request $request, ActionDispatcher $dispatcher, string $order): Response|RedirectResponse
    {
        $model = $this->payableOrderFor($dispatcher, $order);

        $ownPage = $this->registrationPageFor($model);

        if ($ownPage !== null) {
            return $ownPage;
        }

        $redirect = $this->consentRedirect(
            $request,
            $this->consentSlots->contributions(),
            route('commerce.pay.order.confirm', ['order' => $model->getKey()], absolute: false),
        );

        if ($redirect !== null) {
            return $redirect;
        }

        $accounts = $this->offeredAccounts($model);
        $choice = $this->confirmedChoiceFor($request, $model, $accounts);

        if ($choice === null || $this->refusalReason($dispatcher, $model, $this->holdFor($model)) !== null) {
            return redirect()->route('commerce.pay.order.show', ['order' => $model->getKey()]);
        }

        $single = $this->hasNoStepOne($model, $accounts);

        return Inertia::render('pay/Confirm', [
            ...$this->confirmationProps($dispatcher, $model, $choice, single: $single),
            'startUrl' => route('commerce.pay.order.start', ['order' => $model->getKey()], absolute: false),
            'backUrl' => $single
                ? null
                : route('commerce.pay.order.show', ['order' => $model->getKey()], absolute: false),
        ]);
    }

    /**
     * One more attempt on that order (GitLab #5). Nothing about the cart is
     * touched: no reuse branch, no `expires_at`, no second order — the
     * adapter is handed the very order that is already pending, and writes
     * one more `Payment` row for the attempt
     * (`payments_provider_external_id_unique` is per PSP session and is
     * untroubled by that).
     *
     * A refusal is a validation error on `account` naming the reason, not a
     * 409: this page is reached from a mail, and a payer who arrives one
     * minute after the reservation lapsed deserves a sentence rather than
     * an error page.
     */
    public function startOrder(Request $request, ActionDispatcher $dispatcher, string $order): SymfonyResponse
    {
        $model = $this->payableOrderFor($dispatcher, $order);

        $ownPage = $this->registrationPageFor($model);

        if ($ownPage !== null) {
            return $ownPage;
        }

        $redirect = $this->consentRedirect(
            $request,
            $this->consentSlots->contributions(),
            route('commerce.pay.order.confirm', ['order' => $model->getKey()], absolute: false),
        );

        if ($redirect !== null) {
            return $redirect;
        }

        // Before validation (review 6 parked nit B): a POST against an order
        // whose reservation has lapsed answered with an `accept_terms` error
        // about a form this page hides, instead of with the refusal itself.
        $refusal = $this->refusalReason($dispatcher, $model, $this->holdFor($model));

        if ($refusal !== null) {
            throw ValidationException::withMessages(['account' => $refusal]);
        }

        $choice = $this->startingChoiceFor($request, $model);

        if ($choice === null) {
            throw ValidationException::withMessages([
                'account' => __('Choose one of the offered payment options.'),
            ]);
        }

        $context = $this->bindingContextForOrder($model, self::providerOf($choice));
        $consentSlots = $this->consentSlots->contributions($context);

        $this->validateDeclaration($request, $consentSlots, self::keyOf($choice));

        $this->emitConsent($request, $model, $context, $consentSlots);

        /** @var CheckoutRedirect $checkout */
        $checkout = $dispatcher->dispatch(StartOrderPayment::class, $model, $choice, $this->invoicePartyFor($request, $model, $choice));

        $this->forgetCheckoutChoice($request, $model);

        return Inertia::location($checkout->url);
    }

    /**
     * Step one's write: record which offered method the payer picked.
     *
     * A refusal is a validation error on `account`, the same as any other
     * rejected form field — a key that is unknown, not offered, or another
     * brand's all land here alike (redirect-back-with-errors for a normal
     * request; Inertia's XHR client surfaces it on the page's shared
     * `errors` prop instead of following the redirect).
     */
    private function chooseAccountFor(Request $request, Order $order): void
    {
        $key = $this->postedChoiceKey($request);

        // #619: the invoice, where the order's lines allow it, with the full
        // address it needs — refused on the fields of this step.
        if ($this->isInvoiceChoice($key)) {
            if (! $this->offered->offersInvoiceForOrder($order)) {
                throw ValidationException::withMessages([
                    'account' => __('Choose one of the offered payment options.'),
                ]);
            }

            /** @var array<string, mixed> $billing */
            $billing = $request->validate(self::billingFieldRules());

            InvoiceRoute::guardBillingParty($this->invoicePartyOf($request, $order, self::billingValues($billing)));

            $this->rememberAccountId($request, self::CHOICE_SCOPE, (string) $order->getKey(), InvoiceRoute::KEY);
            $this->rememberBilling($request, self::CHOICE_SCOPE, (string) $order->getKey(), $billing);

            return;
        }

        $account = $this->offeredAccountFor($key, $this->offeredAccounts($order));

        if ($account === null) {
            throw ValidationException::withMessages([
                'account' => __('Choose one of the offered payment options.'),
            ]);
        }

        $this->rememberAccountId($request, self::CHOICE_SCOPE, (string) $order->getKey(), (string) $account->getKey());
    }

    /**
     * The method step one recorded — an offered account, or the invoice
     * (#619) — or null: no choice on record, or one that is no longer offered
     * (an account disconnected between the two steps, an invoice issued
     * since). Null sends the payer back to step one rather than resolving a
     * list against a provider they did not pick.
     *
     * @param  Collection<int, SettlementAccount>  $accounts
     */
    private function confirmedChoiceFor(Request $request, Order $order, Collection $accounts): SettlementAccount|InvoiceRoute|null
    {
        $chosen = $this->rememberedAccountId($request, self::CHOICE_SCOPE, (string) $order->getKey());

        if ($this->isInvoiceChoice($chosen)) {
            return $this->offered->offersInvoiceForOrder($order) ? new InvoiceRoute : null;
        }

        if ($chosen !== null) {
            return $this->offeredAccountFor($chosen, $accounts);
        }

        // A brand that offers a single account **has no step one**
        // (D-CPL-07), so there is nothing for it to have remembered and the
        // only account it offers is the one this page resolves its list
        // against. Demanding a session entry there would refuse a payer
        // whose session was recycled between two requests, over a choice
        // that never existed. With two or more accounts, nothing on record
        // means nothing chosen — and so it does beside an invoice.
        return $this->hasNoStepOne($order, $accounts) ? $accounts->first() : null;
    }

    /**
     * The same question at the moment the checkout starts. With two or more
     * methods the remembered one is the only answer: a POST naming another
     * provider is a declaration about a list this payer was never shown.
     */
    private function startingChoiceFor(Request $request, Order $order): SettlementAccount|InvoiceRoute|null
    {
        return $this->confirmedChoiceFor($request, $order, $this->offeredAccounts($order));
    }

    /**
     * Whether this order's pay page skips step one (D-CPL-07): one account on
     * offer and no invoice beside it.
     *
     * @param  Collection<int, SettlementAccount>  $accounts
     */
    private function hasNoStepOne(Order $order, Collection $accounts): bool
    {
        return $accounts->count() === 1 && ! $this->offered->offersInvoiceForOrder($order);
    }

    /**
     * The address step one collected for an invoice (#619), on top of the
     * name and email the order already carries; null for an account, which
     * keeps the order's party.
     */
    private function invoicePartyFor(Request $request, Order $order, SettlementAccount|InvoiceRoute $choice): ?BillingPartyData
    {
        if (! $choice instanceof InvoiceRoute) {
            return null;
        }

        return $this->invoicePartyOf($request, $order, $this->rememberedBilling($request, self::CHOICE_SCOPE, (string) $order->getKey()));
    }

    /**
     * @param  array{billingOrganizationName: string|null, billingAddressLine: string|null, billingPostalCode: string|null, billingCity: string|null, billingCountryCode: string|null, billingVatId: string|null}  $billing
     */
    private function invoicePartyOf(Request $request, Order $order, array $billing): BillingPartyData
    {
        $existing = $order->billing_party;

        return self::billingPartyOf(
            $existing->recipientName ?? (string) $request->user()->name,
            $existing->email ?? (string) $request->user()->email,
            $billing,
            invoice: true,
        );
    }

    /** Starting, like landing on step one, forgets the choice and the address. */
    private function forgetCheckoutChoice(Request $request, Order $order): void
    {
        $this->forgetAccountChoice($request, self::CHOICE_SCOPE, (string) $order->getKey());
        $this->forgetBilling($request, self::CHOICE_SCOPE, (string) $order->getKey());
    }

    private static function providerOf(SettlementAccount|InvoiceRoute $choice): string
    {
        return $choice instanceof InvoiceRoute ? InvoiceRoute::KEY : $choice->provider;
    }

    /** The method key the confirmation step posts back for the choice. */
    private static function keyOf(SettlementAccount|InvoiceRoute $choice): string
    {
        return $choice instanceof InvoiceRoute ? InvoiceRoute::KEY : (string) $choice->getKey();
    }

    /**
     * The props both confirmation panes share (ADR-0066 §6.3).
     *
     * The texts come from the slot, resolved with the chosen provider in the
     * context, so the list is the one this purchase is actually under. The
     * page renders what comes back and still learns nothing about policies.
     *
     * @return array<string, mixed>
     */
    private function confirmationProps(ActionDispatcher $dispatcher, Order $order, SettlementAccount|InvoiceRoute $choice, bool $single): array
    {
        return [
            'order' => [
                'id' => $order->getKey(),
                'status' => $order->status->value,
                'currency' => $order->currency,
                // #244: an order carries the treatment settlement
                // resolved for it, and under the §19 election there is no
                // VAT in this total at all — the label says so instead of
                // claiming one. The snapshot, never `total_tax === '0.00'`.
                'smallBusinessScheme' => $order->tax_treatment === TaxTreatment::SmallBusiness,
                'totalNet' => $order->total_net,
                'totalTax' => $order->total_tax,
                'totalGross' => $order->total_gross,
                'lines' => self::lineProps($order),
            ],
            'account' => ($choice instanceof InvoiceRoute
                ? CheckoutAccountData::ofInvoice(InvoiceRoute::termsDaysOf($order->lines))
                : CheckoutAccountData::ofAccount($choice, $this->registry->forProvider($choice->provider))
            )->toArray(),
            // #619: an invoice resolves the texts bound to `settlement_provider = invoice`.
            'consentSlots' => $this->consentSlots->contributions(
                $this->bindingContextForOrder($order, self::providerOf($choice)),
            ),
            'singleAccount' => $single,
            // Carried onto step two as well, because a brand with a single
            // account never sees step one and the deadline is the payer's
            // to know (#131, ADR-0055 point 4). Stated once, never ticking.
            'holdUntil' => $this->holdFor($order)?->toIso8601String(),
            'paymentStatus' => $this->latestPaymentFor($dispatcher, $order)?->status->value,
            // ADR-0057 point 4: a reversed order is owed back by a day, and
            // that day is what a payer on this page needs, not the hold.
            'repayDueOn' => $this->payLink->deadlineReversalFor($order)?->repay_due_on?->toDateString(),
            // Of the *order*, not of the account chosen here: a payer who
            // ordered by transfer and now switches to a card must not see
            // the transfer's due day stated as a hold (#358).
            ...$this->paymentWindow->deferredSettlementProps($order),
        ];
    }

    /**
     * `account` + `accept_terms`, against the provider step one recorded
     * (ADR-0066 §6.3 point 3).
     *
     * The posted account has to be the remembered one: a POST naming another
     * provider is a declaration about a list this payer was never shown, and
     * the answer is to go back and be shown it. `accepted` puts the error on
     * `accept_terms`, which is the field the control raised it from
     * (ADR-0055), and is demanded only where something applies to accept.
     *
     * @param  list<array{module: string, component: string, props: array<string, mixed>}>  $consentSlots
     */
    private function validateDeclaration(Request $request, array $consentSlots, string $expectedKey): void
    {
        // A method key: an account's ULID, or `invoice` (#619). It is
        // compared with the remembered one below, which is the real check.
        $validated = $request->validate($this->consentSlots->declarationRequired($consentSlots)
            ? ['account' => ['required', 'string', 'max:32'], 'accept_terms' => ['accepted']]
            : ['account' => ['required', 'string', 'max:32']]);

        if ($validated['account'] !== $expectedKey) {
            throw ValidationException::withMessages([
                'account' => __('The payment option changed. Please confirm the documents for the option you picked.'),
            ]);
        }
    }

    /**
     * Recorded before the payer leaves for the provider: the declaration is
     * what authorizes the payment, and a provider failure a moment later
     * must not lose the record that it was made. Compliance decides which
     * documents and which version — Commerce never writes a consent row
     * (ADR-0004) — and it resolves the very context this page rendered,
     * which travels on the event (D-CPL-07 point 4).
     *
     * `$request->user()` is never null here: the route carries `auth` since
     * #2, precisely because a declaration that cannot be recorded against a
     * subject is not a declaration (see the route file).
     *
     * @param  array<string, mixed>  $context
     * @param  list<array{module: string, component: string, props: array<string, mixed>}>  $consentSlots
     */
    private function emitConsent(Request $request, Order $order, array $context, array $consentSlots): void
    {
        if (! $this->consentSlots->declarationRequired($consentSlots)) {
            return;
        }

        event(new CheckoutConsentGiven(
            brandId: $order->brand_id,
            subjectId: (string) $request->user()->getAuthIdentifier(),
            captureContext: 'checkout',
            acceptedAt: now()->toIso8601String(),
            bindingContext: self::eventBindingContext($context),
            orderId: (string) $order->getKey(),
        ));
    }

    /**
     * The slot context flattened into the bag the event carries: the lines'
     * own scalars plus the provider and the order.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private static function eventBindingContext(array $context): array
    {
        /** @var array<string, mixed> $bag */
        $bag = is_array($context['bindingContext'] ?? null) ? $context['bindingContext'] : [];

        $bag['settlement_provider'] = $context['settlementProvider'] ?? null;
        $bag['order_id'] = $context['orderId'] ?? null;

        return $bag;
    }

    /**
     * The order this request may pay, or 404. The Query is the
     * authorization (see `showOrder()`): it holds only the signed-in
     * person's own orders.
     */
    private function payableOrderFor(ActionDispatcher $dispatcher, string $order): Order
    {
        /** @var Order|null $model */
        $model = $dispatcher->query(MyOrderQuery::class, $order)->first();

        abort_if($model === null, 404);

        return $model;
    }

    /**
     * A registration order's own public checkout page, or null when this is
     * not a registration order (whole-branch review finding 7, review 6
     * parked nit A).
     *
     * A direct registration order carries a payer
     * (`CreateOrderOnSettlementRequested` passes the registrant), so the
     * buyer check above passes and this page used to render one order at
     * two payable URLs that refused it differently — `abort(409)` on one,
     * a form error on the other, and only one of them showing the deadline.
     * The order-addressed pair exists for a cart order (ADR-0047), which
     * has no registration ULID to be addressed by; a registration order has
     * one, and `ADR-0039`'s page is where it is paid.
     */
    private function registrationPageFor(Order $order): ?RedirectResponse
    {
        if ($order->settles_type !== 'registration') {
            return null;
        }

        return redirect()->route('commerce.pay.show', ['registration' => $order->settles_id]);
    }

    /**
     * Why this order cannot be paid right now, in the payer's own words, or
     * null when it can. Four refusals and no others: the order is no longer
     * owed, a payment already succeeded, the reservation the first placement
     * fixed has run out, or a deadline has — the cart hold for a pending
     * cart order, the repayment day for a reversed one (ADR-0057 point 4),
     * the payment window for a direct registration order.
     *
     * `$paymentSucceeded`, when the caller already knows the answer (`start()`
     * asks the same question again for its own hard 409), skips the repeat
     * `Payment::…->exists()` query rather than running it twice per request.
     * `$deadlineReversal` does the same for the reversal row a rendering
     * caller also needs for its `repayDueOn` prop (re-review N5).
     */
    private function refusalReason(
        ActionDispatcher $dispatcher,
        Order $order,
        ?CarbonInterface $hold,
        ?bool $paymentSucceeded = null,
        ?PaymentReversal $deadlineReversal = null,
    ): ?string {
        // ADR-0057 point 3: a reversed order is owed again and stays payable.
        if (! in_array($order->status, [OrderStatus::Pending, OrderStatus::PaymentReversed], true)) {
            return __('This order is no longer awaiting payment.');
        }

        if ($paymentSucceeded ?? $this->paymentSucceededFor($dispatcher, $order)) {
            return __('This order is already settled.');
        }

        // A *pending* cart order's hold is what reserves its stock and its
        // registration lines (ADR-0047 point 4). Past it, `ExpireCarts` is
        // about to cancel the order, and taking money for it would sell
        // what has just been given back. A cart order with no cart left has
        // nothing to reserve either, so a missing hold refuses too.
        //
        // A *reversed* one is exempt (ADR-0057 point 3, GitLab #186): the
        // chargeback lands days after `Cart::CHECKOUT_GRACE_MINUTES` has
        // run out, so this refusal closed the only self-service way back to
        // the money for every reversed cart order there is. Nothing is
        // held that could be sold twice — `ExpireCarts` sweeps a
        // `pending` order only, so a reversed one is never cancelled, and
        // what its lines claim was handed over when it was first paid.
        //
        // And a deferred order is exempt as well (ADR-0071 point 7): its
        // deadline is shown, never enforced. Neither a missing cart hold (an
        // on-site cart order has none) nor a passed due day may refuse a
        // payer who wants to pay — by transfer after all, or another way.
        //
        // So is an order whose route is its invoice (#619, ADR-0081 point
        // 2): the Rechnung's terms bind it, not the cart hold, and the payer
        // may still pay it here online.
        $awaitsDeferred = $this->paymentWindow->awaitsDeferredSettlement($order);

        if ($order->status === OrderStatus::Pending
            && $order->settles_type === 'cart'
            && ! $awaitsDeferred
            && ($hold === null || $hold->isPast())
            && ! $this->paymentWindow->isInvoiced($order)) {
            return __('The reservation for this order has run out.');
        }

        // ADR-0057 point 4: a reversed order is owed back by a day, and
        // `commerce:cancel-unpaid-reversals` cancels it once that day has
        // gone. The page refuses from the same moment the sweep would act,
        // rather than offering a button for money the brand has already
        // stopped asking for until the next daily run.
        //
        // `repaymentLapsed()` is the sweep's whole decision, not just its
        // date (re-review N2): an order whose admission was already used is
        // never cancelled — it becomes an open receivable the dunning ladder
        // chases — and refusing that one on the date alone would dead-end
        // the very "Pay now" link the brand is dunning for.
        if ($order->status === OrderStatus::PaymentReversed) {
            $reversal = $deadlineReversal ?? $this->payLink->deadlineReversalFor($order);

            if ($this->payLink->repaymentLapsed($order, $reversal)) {
                return __('The deadline to put this payment back was :date.', [
                    'date' => $reversal?->repay_due_on?->toDateString() ?? '',
                ]);
            }
        }

        // #131, whole-branch review finding 2: a *direct* registration
        // order has no cart, and until this branch nothing on the payer's
        // side knew it had a deadline at all —
        // `ExpireRegistrationOrders` cancelled it sixty minutes after
        // placement while this page still offered a pay button. A missing
        // window is not a refusal here, unlike the cart arm: a
        // bank-transfer brand's order genuinely has none and stays payable
        // for as long as the transfer takes.
        if ($order->settles_type === 'registration' && ! $awaitsDeferred && $this->paymentWindow->hasClosed($hold)) {
            return __('The payment window for this order has run out.');
        }

        return null;
    }

    /**
     * The deadline this order carries, or null when it has none.
     *
     * Read, never written: a cart order's hold is fixed by the first
     * placement and a retry does not renew it (review 6 finding 3), and a
     * registration order's window runs from the moment the order was placed.
     * `Settlement\PaymentWindow` owns the rule for both, so no page can
     * promise a deadline `ExpireRegistrationOrders` does not keep.
     */
    private function holdFor(Order $order): ?CarbonInterface
    {
        return $this->paymentWindow->endsFor($order);
    }

    private function latestPaymentFor(ActionDispatcher $dispatcher, Order $order): ?Payment
    {
        /** @var Payment|null $payment */
        $payment = $dispatcher->query(MyOrderPaymentsQuery::class, $order)
            ->latest('created_at')
            ->first();

        return $payment;
    }

    private function paymentSucceededFor(ActionDispatcher $dispatcher, Order $order): bool
    {
        return $dispatcher->query(MyOrderPaymentsQuery::class, $order)
            ->where('status', PaymentStatus::Succeeded)
            ->exists();
    }

    /**
     * The consent screen when this payer owes agreement to a contract text,
     * null when they do not (GitLab #205). `$intended` is the page they are
     * on, never the POST they sent: agreeing has to land them back here,
     * and a consent screen may not replay a purchase.
     *
     * @param  list<array{module: string, component: string, props: array<string, mixed>}>  $consentSlots
     */
    private function consentRedirect(Request $request, array $consentSlots, string $intended): ?RedirectResponse
    {
        $outstandingUrl = $this->consentSlots->outstandingUrl($consentSlots);

        if ($outstandingUrl === null) {
            return null;
        }

        $request->session()->put('url.intended', $intended);

        return redirect()->to($outstandingUrl);
    }

    /**
     * The payer's own latest order settling this registration: ADR-0036
     * makes "one order per registration" false, and the payable one is the
     * newest. Brand-scoped implicitly — this runs on the brand host.
     *
     * Null rather than a `firstOrFail()` 404 since #210: there
     * may be no order at all and the money may still be owed, in the cart
     * (ADR-0080). `cartHandoff()` is
     * what decides between that and somebody else's order (#185).
     */
    private function orderFor(ActionDispatcher $dispatcher, string $registration): ?Order
    {
        /** @var Order|null $order */
        $order = $dispatcher->query(MyRegistrationOrderQuery::class, $registration)->first();

        if ($order === null) {
            return null;
        }

        // The payable order is the registration's newest overall, and the
        // settlement slot picks it that way: when somebody else's order (or
        // one naming no payer) is newer than the payer's own, this is not
        // the payer's page, and `cartHandoff()` answers the 404. The two
        // must never disagree.
        /** @var Order|null $newestOther */
        $newestOther = $dispatcher->query(OthersRegistrationOrdersQuery::class, $registration)
            ->latest('created_at')
            ->orderByDesc('id')
            ->first();

        if ($newestOther !== null && (
            $newestOther->created_at > $order->created_at
            || ($newestOther->created_at->eq($order->created_at) && $newestOther->id > $order->id)
        )) {
            return null;
        }

        return $order;
    }

    /**
     * Where a registration with no order of the payer's is paid (#210).
     *
     * First, a registration whose order is somebody else's, or names no
     * payer, is the stranger's 404 of GitLab #185 — `orderFor()` cannot tell
     * that from "no order", and answering the cart's story to a stranger
     * would turn a 404 into a redirect (`OthersRegistrationOrdersQuery`).
     *
     * An `instant` settlement request became a cart line rather than an
     * order (ADR-0080) — and this route,
     * the one the registrant's mail and the settlement slot used to point
     * at, answered a blank 404 to a person who wanted to pay. It now hands
     * them to the cart, which holds the totals, the consent block and the
     * checkout button.
     *
     * Only a *live* line redirects: an expired or checked-out cart no
     * longer has anything payable here, and sending the payer to an empty
     * cart would be a second dead end. A line still inside its undo window
     * (#219, `removedLines`) counts as before.
     *
     * Those, and a genuinely unknown registration, go back to the
     * registration page carrying the sentence — not `abort(404, $message)`.
     * The production error page is `errors::404`, which yields a hard-coded
     * `__('Not Found')` into `errors::minimal`: the message handed to
     * `abort()` is rendered nowhere and the person is told nothing at all.
     * A redirect with a flash is the only shape that actually reaches them.
     * `Route::has()` because Registration's account routes are its own to
     * publish; without them the bare 404 is still better than a redirect to
     * nowhere.
     */
    private function cartHandoff(ActionDispatcher $dispatcher, string $registration): RedirectResponse
    {
        abort_if($dispatcher->query(OthersRegistrationOrdersQuery::class, $registration)->exists(), 404);

        // Scoped to the caller's own cart (branch review finding 9) by
        // `MyCartQuery`: any signed-in account on the brand could otherwise
        // hand a stranger's registration ULID to this route and be told
        // "waiting in your cart", which is #185's rule ("the ULID addresses,
        // it does not authorize") not applied on this branch.
        // `PlaceRegistrationLineInCart` opens the cart for the registrant, so
        // the registrant's own line is the only one this can ever be about.
        $registrationLine = fn (Builder $lines): Builder => $lines
            ->where('kind', CartLineKind::Registration)
            ->where('ref_id', $registration);

        $liveLine = $dispatcher->query(MyCartQuery::class)
            ->where('expires_at', '>', now())
            ->where(fn (Builder $carts): Builder => $carts
                ->whereHas('lines', $registrationLine)
                ->orWhereHas('removedLines', $registrationLine))
            ->exists();

        if (! $liveLine) {
            abort_unless(Route::has('registration.mine.show'), 404, __('No payment is open for this registration.'));

            Inertia::flash('toast', ['type' => 'info', 'message' => __('No payment is open for this registration.')]);

            return redirect()->route('registration.mine.show', ['registration' => $registration]);
        }

        Inertia::flash('toast', ['type' => 'info', 'message' => __('This registration is waiting in your cart — check out there.')]);

        return redirect()->route('commerce.cart.show');
    }

    /**
     * The order's lines as both pay pages show them — the same
     * `MyOrderLineData` shape "my orders" renders, so a registration line
     * links to its registration and a product line to its shop page
     * (bugfix round 2026-09-21, Task 17b) instead of printing plain labels.
     *
     * @return list<array<string, mixed>>
     */
    private static function lineProps(Order $order): array
    {
        $productUrls = app(ProductPageUrls::class)->forVariantIds(
            $order->lines->where('settles_kind', 'product')->pluck('settles_ref'),
        );

        return array_values($order->lines->map(
            fn (OrderLine $line): array => MyOrderLineData::ofLine($line, $productUrls)->toArray(),
        )->all());
    }

    /**
     * Every account the payer may choose from (ADR-0046, ADR-0071): the
     * shared predicate, narrowed for a shop-only cart order and by the lists
     * of payment methods the order lines carry (ADR-0091 point 4).
     *
     * @return Collection<int, SettlementAccount>
     */
    private function offeredAccounts(Order $order): Collection
    {
        return $this->offered->forOrder($order);
    }

    /**
     * The choice list step one renders (ADR-0091 point 3): the offer in the
     * order the list shows it, as the page's account objects.
     *
     * The invoice comes last where the order's lines allow it (#619).
     *
     * @param  Collection<int, SettlementAccount>  $accounts
     * @return list<array<string, mixed>>
     */
    private function choiceListOf(Order $order, Collection $accounts, bool $invoiceOffered): array
    {
        return [
            ...array_values($this->defaults->orderedAccounts($accounts)->map(
                fn (SettlementAccount $account): array => CheckoutAccountData::ofAccount(
                    $account,
                    $this->registry->forProvider($account->provider),
                )->toArray(),
            )->all()),
            ...($invoiceOffered ? [CheckoutAccountData::ofInvoice(InvoiceRoute::termsDaysOf($order->lines))->toArray()] : []),
        ];
    }

    /**
     * The value of the radio ticked in advance: the account of the method the
     * order's lines, the brand and the offer settle on
     * (`DefaultPaymentMethod`). Null while nothing is offered.
     *
     * @param  Collection<int, SettlementAccount>  $accounts
     */
    private function defaultChoiceOf(Order $order, Collection $accounts, bool $invoiceOffered): ?string
    {
        return $this->defaults->choiceFor((string) $order->brand_id, $order->lines, $accounts, $invoiceOffered);
    }
}
