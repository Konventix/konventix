<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Commerce\Actions\ConnectSettlementAccount;
use Konventix\Commerce\Actions\DeleteStripeSettings;
use Konventix\Commerce\Actions\DisconnectSettlementAccount;
use Konventix\Commerce\Actions\SaveStripeSettings;
use Konventix\Commerce\Actions\UpdateSettlementAccountDetails;
use Konventix\Commerce\Actions\UpdateSettlementAccountLabel;
use Konventix\Commerce\Data\BankTransferDetailsData;
use Konventix\Commerce\Data\CommerceBrandSettingsData;
use Konventix\Commerce\Data\ConnectBankTransferData;
use Konventix\Commerce\Data\ConnectOnSiteData;
use Konventix\Commerce\Data\OnSiteDetailsData;
use Konventix\Commerce\Data\SaveStripeSettingsData;
use Konventix\Commerce\Data\StripeSetupData;
use Konventix\Commerce\Data\UpdateSettlementAccountLabelData;
use Konventix\Commerce\Exceptions\BrandAlreadyHasLiveProviderException;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Queries\SettlementAccountsQuery;
use Konventix\Commerce\Queries\SettlementBrandSettingsQuery;
use Konventix\Commerce\Settlement\OfferedSettlementAccounts;
use Konventix\Commerce\Settlement\SettlementProviders;
use Konventix\Commerce\Settlement\Stripe\StripeCredentials;
use Konventix\Commerce\Settlement\Unzer\UnzerApi;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;
use Konventix\Platform\Slots\SlotRegistry;

/**
 * Operator console: where each brand's money goes (ADR-0007/ADR-0039).
 * Route middleware already requires the admin host, auth and
 * `platform.access-admin`; every operation here additionally requires
 * `commerce.manage-settlement-account` — changing a brand's settlement
 * route is deliberately not day-to-day treasury work.
 *
 * Dispatcher-only (ADR-0015, Commerce spec §3.1): reads go through
 * `SettlementAccountsQuery` and `SettlementBrandSettingsQuery`, writes through
 * the six settlement Actions, whose capability and row rule the dispatcher
 * checks. Each method opens with a Query, which is the capability check, so a
 * person without it is told 403 before any 422 or 404, as `Gate::authorize`
 * told them.
 *
 * Two connect shapes: Stripe is a local enablement flag on the one account
 * this instance holds (ADR-0058 point 3) — no Stripe call, no onboarding,
 * no external redirect — while Mollie and Unzer take the brand's own key in
 * one step, and Unzer additionally registers this deployment's webhook
 * endpoint on the account, because Unzer notifies per account, not per
 * payment. The instance's own Stripe keys are set once, in this console's
 * Stripe card, not per brand (`saveStripeSettings()`).
 *
 * Every confirmation here goes out as `Inertia::flash('toast', …)`, because
 * that is the only channel the layout renders (`resources/js/lib/flashToast.ts`);
 * a `->with('success', …)` reaches nothing and reads like it worked.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class SettlementAccountAdminController
{
    public function index(ActionDispatcher $dispatcher, StripeCredentials $credentials, SlotRegistry $slots, ConsoleScope $scope, ConsoleSelection $selection, OfferedSettlementAccounts $offered): Response
    {
        // The Query first: it is the capability check.
        $accountRows = $dispatcher->query(SettlementAccountsQuery::class, $scope->brandIds());

        // ADR-0046: a brand may hold several live accounts at once, one per
        // provider — the console lists them all, ordered the same way
        // `liveAccountsFor()` would (oldest connection first).
        $accounts = $accountRows
            ->whereNull('disconnected_at')
            ->orderBy('connected_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->groupBy('brand_id');

        // ADR-0057 point 4: how long a payer has to put back money that was
        // reversed. A brand that never opened the form has no row; `ofRow()`
        // answers its defaults.
        $brandSettings = $dispatcher->query(SettlementBrandSettingsQuery::class, $scope->brandIds())->get()->keyBy('brand_id');

        return Inertia::render('admin/settlement-accounts/Index', [
            // #222: this is where an operator switches a brand's selling on,
            // and a brand whose checkout resolves no AGB and no
            // Widerrufsbelehrung sells anyway — the decision is "warn only".
            // Compliance owns that fact and Commerce may not ask it directly
            // (ADR-0004), so the page declares a slot and renders whatever
            // comes back, exactly as the public shop does for Registration.
            'slots' => $slots->for('admin.settlement-accounts')
                ->map(fn (array $entry): array => [
                    'module' => $entry['module'],
                    'component' => $entry['component'],
                    'props' => $entry['props'],
                ])
                ->all(),
            // This instance's own Stripe account (ADR-0058 point 2): the
            // console is where an operator sets or rotates the key, and
            // where they find out one is missing — so it carries which
            // key is installed (mode and last four, never the value),
            // where it came from, and the webhook endpoint of *this*
            // instance with the seven events it has to be subscribed to.
            'stripeSetup' => StripeSetupData::ofCredentials($credentials)->toArray(),
            // D-SEL-01: one card per brand, so the selection preselects (the
            // selected brand's card comes first) instead of filtering.
            'selectedBrandId' => $selection->brandId(),
            'brands' => $selection->selectedFirst($scope->brands())
                ->map(function (Brand $brand) use ($accounts, $brandSettings, $offered): array {
                    $brandAccounts = $accounts->get((string) $brand->getKey()) ?? collect();

                    return [
                        'id' => (string) $brand->getKey(),
                        'name' => $brand->name,
                        'accounts' => $brandAccounts
                            ->map(fn (SettlementAccount $account): array => $this->accountProps($account))
                            ->values()
                            ->all(),
                        'connectableProviders' => array_values(array_diff(
                            SettlementProviders::CONNECTABLE,
                            $brandAccounts->pluck('provider')->all(),
                        )),
                        'commerceSettings' => CommerceBrandSettingsData::ofRow(
                            $brandSettings->get((string) $brand->getKey()),
                        )->toArray(),
                        // ADR-0081 point 3: nothing a payer can choose, so paid
                        // registrations and products cannot be checked out here.
                        'takesNoPayment' => $offered->forBrand((string) $brand->getKey())->isEmpty(),
                    ];
                })
                ->values()
                ->all(),
        ]);
    }

    /**
     * Enables Stripe for a brand (ADR-0058 point 3). A Stripe row means
     * "this brand sells through the Stripe account this instance holds",
     * so this creates the row and nothing else: no account is created at
     * Stripe, no onboarding is started, and the operator is redirected
     * back to the page they came from rather than out of the SPA.
     *
     * Whether the brand is actually *offered* Stripe at checkout is a
     * separate question this deliberately does not gate on — a brand may
     * be enabled before the operator has entered the key, and
     * `SettlementAccount::isOffered()` answers it live.
     */
    public function connectStripe(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $this->requireManageSettlementAccounts($dispatcher);

        $data = $request->validate([
            'brand_id' => ['required', 'ulid', new VisibleBrand],
            'checkout_label' => ['nullable', 'string', 'max:80'],
            // Stripe caps the *combined* descriptor — its account's own
            // prefix, a separator, then this suffix — at 22 characters, and
            // an overflow is refused rather than reliably truncated. The
            // prefix cannot be read from here: `fetchAccount()` went with
            // Connect (ADR-0058), and there is no other API that hands it
            // over. So the budget is the worst legal case rather than a
            // lookup — Stripe allows a prefix of 2 to 10 characters, which
            // with its separator leaves 11, and this keeps 10. A brand that
            // wants more than ten characters on the payer's statement should
            // shorten the account's prefix in the Stripe dashboard.
            // `StripeSettlementAdapter::startCheckout()` retries without the
            // suffix if Stripe refuses it anyway, so a wrong guess here can
            // never cost a payment.
            //
            // Stripe additionally refuses `<`, `>`, `\`, `"` and `'`
            // outright, and wants at least one latin letter.
            'statement_descriptor_suffix' => [
                'nullable',
                'string',
                'max:'.SettlementProviders::STATEMENT_DESCRIPTOR_SUFFIX_MAX,
                'regex:'.SettlementProviders::STATEMENT_DESCRIPTOR_SUFFIX_PATTERN,
            ],
        ]);

        $brand = $scope->brand($data['brand_id']) ?? abort(404);

        try {
            $dispatcher->dispatch(
                ConnectSettlementAccount::class,
                (string) $brand->getKey(),
                SettlementProviders::STRIPE,
                label: 'Stripe',
                checkoutLabel: $data['checkout_label'] ?? null,
                statementDescriptorSuffix: $data['statement_descriptor_suffix'] ?? null,
            );
        } catch (BrandAlreadyHasLiveProviderException) {
            return back()->withErrors(['provider' => __('This brand already has a live :provider account.', ['provider' => 'Stripe'])]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Stripe enabled for this brand.')]);

        return redirect()->route('admin.settlement-accounts.index');
    }

    /**
     * Sets or replaces this instance's own Stripe account (ADR-0058
     * point 2). Operator-level, not per brand: Konventix is not a
     * marketplace, so one instance settles into one Stripe account. The
     * write and its audit line are `SaveStripeSettings`.
     */
    public function saveStripeSettings(SaveStripeSettingsData $data, ActionDispatcher $dispatcher, OperatorContext $operator): RedirectResponse
    {
        $this->requireManageSettlementAccounts($dispatcher);

        $dispatcher->dispatch(SaveStripeSettings::class, (string) $operator->id(), $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Stripe account saved.')]);

        return redirect()->route('admin.settlement-accounts.index');
    }

    /**
     * Clears the console-entered keys. Not a disconnect: the environment
     * pair, if this deployment has one, takes over again the moment the
     * row is gone — which is exactly the fallback half of ADR-0058
     * point 2, and why clearing is safe to offer.
     */
    public function clearStripeSettings(ActionDispatcher $dispatcher, OperatorContext $operator): RedirectResponse
    {
        $this->requireManageSettlementAccounts($dispatcher);

        $dispatcher->dispatch(DeleteStripeSettings::class, (string) $operator->id());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Stripe keys cleared — the environment applies again.')]);

        return redirect()->route('admin.settlement-accounts.index');
    }

    public function connectMollie(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $this->requireManageSettlementAccounts($dispatcher);

        $data = $request->validate([
            'brand_id' => ['required', 'ulid', new VisibleBrand],
            'api_key' => ['required', 'string', 'min:10'],
        ]);

        try {
            $dispatcher->dispatch(
                ConnectSettlementAccount::class,
                $data['brand_id'],
                SettlementProviders::MOLLIE,
                label: 'Mollie',
                credentials: ['api_key' => $data['api_key']],
            );
        } catch (BrandAlreadyHasLiveProviderException) {
            return back()->withErrors(['provider' => __('This brand already has a live :provider account.', ['provider' => 'Mollie'])]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Mollie account connected.')]);

        return redirect()->route('admin.settlement-accounts.index');
    }

    public function connectUnzer(Request $request, UnzerApi $unzer, ActionDispatcher $dispatcher): RedirectResponse
    {
        $this->requireManageSettlementAccounts($dispatcher);

        $data = $request->validate([
            'brand_id' => ['required', 'ulid', new VisibleBrand],
            'private_key' => ['required', 'string', 'min:10'],
        ]);

        try {
            /** @var SettlementAccount $account */
            $account = $dispatcher->dispatch(
                ConnectSettlementAccount::class,
                $data['brand_id'],
                SettlementProviders::UNZER,
                label: 'Unzer',
                credentials: ['private_key' => $data['private_key']],
            );
        } catch (BrandAlreadyHasLiveProviderException) {
            return back()->withErrors(['provider' => __('This brand already has a live :provider account.', ['provider' => 'Unzer'])]);
        }

        // Without this registration no Unzer payment would ever settle:
        // Unzer notifies per account (ADR-0039).
        $unzer->registerWebhook(
            route('api.commerce.webhooks.unzer', ['account' => $account->id]),
            $data['private_key'],
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Unzer account connected and webhook registered.')]);

        return redirect()->route('admin.settlement-accounts.index');
    }

    /**
     * Switches bank transfer on for a brand (ADR-0071 point 1/6): the row
     * with the brand's own bank account. Validated after the capability
     * check, never before it — the Data object is built from the request
     * inside.
     */
    public function connectBankTransfer(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $this->requireManageSettlementAccounts($dispatcher);

        $data = ConnectBankTransferData::validateAndCreate($request->all());

        try {
            $dispatcher->dispatch(
                ConnectSettlementAccount::class,
                $data->brandId,
                SettlementProviders::BANK_TRANSFER,
                label: 'Bank transfer',
                checkoutLabel: $data->checkoutLabel,
                details: $data->details()->toDetails(),
            );
        } catch (BrandAlreadyHasLiveProviderException) {
            return back()->withErrors(['provider' => __('This brand already has a live :provider account.', ['provider' => __('Bank transfer (prepayment)')])]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Bank transfer connected — payers can now choose it at checkout.')]);

        return redirect()->route('admin.settlement-accounts.index');
    }

    /**
     * Switches pay at the entrance on for a brand (ADR-0071 point 1).
     */
    public function connectOnSite(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $this->requireManageSettlementAccounts($dispatcher);

        $data = ConnectOnSiteData::validateAndCreate($request->all());

        try {
            $dispatcher->dispatch(
                ConnectSettlementAccount::class,
                $data->brandId,
                SettlementProviders::ON_SITE,
                label: 'On site',
                checkoutLabel: $data->checkoutLabel,
                details: $data->details()->toDetails(),
            );
        } catch (BrandAlreadyHasLiveProviderException) {
            return back()->withErrors(['provider' => __('This brand already has a live :provider account.', ['provider' => __('Pay at the entrance')])]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Pay at the entrance connected — payers can now choose it at checkout.')]);

        return redirect()->route('admin.settlement-accounts.index');
    }

    /**
     * Corrects a deferred row's details in place (ADR-0071 point 6). 404 for
     * a row outside the console scope and for a provider that has none.
     */
    public function updateDetails(string $account, Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $model = $this->findAccount($dispatcher, $scope, $account);

        $details = match ($model->provider) {
            SettlementProviders::BANK_TRANSFER => BankTransferDetailsData::validateAndCreate($request->all()),
            SettlementProviders::ON_SITE => OnSiteDetailsData::validateAndCreate($request->all()),
            default => abort(404),
        };

        $dispatcher->dispatch(UpdateSettlementAccountDetails::class, $model, $details);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Payment details saved.')]);

        return back();
    }

    public function disconnect(string $account, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $dispatcher->dispatch(DisconnectSettlementAccount::class, $this->findAccount($dispatcher, $scope, $account));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account disconnected — the brand settles manually until a new one is connected.')]);

        return redirect()->route('admin.settlement-accounts.index');
    }

    public function updateLabel(string $account, UpdateSettlementAccountLabelData $data, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $dispatcher->dispatch(UpdateSettlementAccountLabel::class, $this->findAccount($dispatcher, $scope, $account), $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account details saved.')]);

        return back();
    }

    /**
     * The page's capability, asked before the request body is looked at: a
     * person without it gets 403 where the gate used to answer, never a 422.
     * The empty brand list reads nothing; the call *is* the check.
     */
    private function requireManageSettlementAccounts(ActionDispatcher $dispatcher): void
    {
        $dispatcher->query(SettlementAccountsQuery::class, []);
    }

    /**
     * The account as the console may see it: found through the Query
     * narrowed to the console scope (the Query checks the capability first,
     * so 403 precedes 404), 404 for anything outside it.
     */
    private function findAccount(ActionDispatcher $dispatcher, ConsoleScope $scope, string $account): SettlementAccount
    {
        /** @var SettlementAccount|null $model */
        $model = $dispatcher->query(SettlementAccountsQuery::class, $scope->brandIds())->find($account);

        abort_if($model === null, 404);

        return $model;
    }

    /**
     * @return array<string, mixed>
     */
    private function accountProps(SettlementAccount $account): array
    {
        return [
            'id' => $account->id,
            'provider' => $account->provider,
            'label' => $account->label,
            'checkoutLabel' => $account->checkout_label,
            'statementDescriptorSuffix' => $account->statement_descriptor_suffix,
            'providerAccountId' => $account->provider_account_id,
            'connectedAt' => $account->connected_at?->toDateString(),
            'offered' => $account->isOffered(),
            // ADR-0071 point 6: the console is the one surface that reads a
            // deferred row's details; every payer-facing prop goes through
            // `CheckoutAccountData`, which has no such field.
            'details' => match ($account->provider) {
                SettlementProviders::BANK_TRANSFER => BankTransferDetailsData::ofDetails($account->details ?? [])->toArray(),
                SettlementProviders::ON_SITE => OnSiteDetailsData::ofDetails($account->details ?? [])->toArray(),
                default => null,
            },
        ];
    }
}
