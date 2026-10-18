<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Registration\Actions\RequestSettlementAgain;
use Konventix\Registration\Data\MyRegistrationData;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Queries\MyRegistrationsQuery;

/**
 * The registrant's own registrations — the account-side counterpart to the
 * organizer's console list, and until it existed there was no page anywhere
 * that answered "what did I sign up for".
 *
 * Authorization is ownership, and it is the read itself:
 * `MyRegistrationsQuery` holds only the reader's rows (ADR-0015 step 2
 * §2.3). Somebody else's registration is absent and answers 404 (R4, §5 #1)
 * — exactly like a registration made with another brand, which the brand
 * scope (ADR-0010) hides on this brand's host even from the account that
 * made it: what ADR-0016's one-account-many-brands means from the outside.
 */
final class MyRegistrationsController
{
    public function __construct(private readonly SlotRegistry $slots) {}

    /**
     * The list, without the cancellations unless they are asked for
     * (GitLab #239).
     *
     * A cancelled registration is history: there is nothing on it the
     * registrant can act on, and an account that registered three times and
     * cancelled twice opened this page on two dead rows. The choice lives in
     * the query string rather than in component state so a reload — or a
     * link someone sends themselves — keeps it, the same reason the console's
     * list filters live in the URL.
     *
     * `cancelledCount` is sent whichever way the toggle stands: the page
     * needs it to label the toggle, and to tell "you have not registered for
     * anything" apart from "everything you registered for was cancelled",
     * which are the same empty list and not the same sentence.
     */
    public function index(Request $request, ActionDispatcher $dispatcher): Response
    {
        $showAll = $request->query('show') === 'all';

        $query = $dispatcher->query(MyRegistrationsQuery::class);

        if (! $showAll) {
            $query->where('status', '!=', RegistrationStatus::Cancelled);
        }

        $registrations = $query->orderByDesc('submitted_at')->get();

        return Inertia::render('registration/my/Index', [
            'registrations' => $this->present($registrations),
            'showAll' => $showAll,
            'cancelledCount' => $dispatcher->query(MyRegistrationsQuery::class)
                ->where('status', RegistrationStatus::Cancelled)
                ->count(),
        ]);
    }

    /**
     * "Pay now" for a confirmed registration whose payable lapsed
     * (ADR-0081 point 5). Same ownership rule as `show()`: another person's
     * registration is not found. The Action decides whether anything is
     * owed; Commerce refuses a second payable, so pressing twice is harmless.
     */
    public function pay(string $registration, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $dispatcher->query(MyRegistrationsQuery::class, $registration)->firstOrFail();

        if ($dispatcher->dispatch(RequestSettlementAgain::class, $model) === true && Route::has('commerce.cart.show')) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Added to your cart — check out when you are ready.')]);

            return to_route('commerce.cart.show');
        }

        Inertia::flash('toast', ['type' => 'info', 'message' => __('There is nothing to pay for this registration right now.')]);

        return to_route('registration.mine.show', ['registration' => $model->getKey()]);
    }

    public function show(string $registration, ActionDispatcher $dispatcher): Response
    {
        $model = $dispatcher->query(MyRegistrationsQuery::class, $registration)->firstOrFail();
        $type = $model->registrationType;

        // R3: the button reads the operation it triggers — whether anything
        // is owed again (the Action's own rule) and whether this reader may
        // ask for it (its gate) — so the two cannot drift.
        $payAgain = RequestSettlementAgain::owesAgain($model, $type)
            && $dispatcher->can(RequestSettlementAgain::class, $model);

        return Inertia::render('registration/my/Show', [
            'payAgainUrl' => $payAgain ? route('registration.mine.pay', ['registration' => $model->getKey()], absolute: false) : null,
            'registration' => $this->present(Collection::make([$model]))[0],
            // The billing block only renders when there is one: a free
            // registration was never asked for an address, and an empty
            // "Billing" heading is an invitation to wonder what is missing.
            'billing' => $model->billing_recipient_name === null ? null : [
                'recipientName' => $model->billing_recipient_name,
                'email' => $model->billing_email,
                'addressLine' => $model->billing_address_line,
                'postalCode' => $model->billing_postal_code,
                'city' => $model->billing_city,
                'countryCode' => $model->billing_country_code,
                'vatId' => $model->billing_vat_id,
            ],
            // What this registration entitles its holder to, in the words the
            // type declared them (ADR-0005). Quantities, not admission
            // tokens: those are Admission's, and it has its own surfaces.
            'grants' => $type === null ? [] : $type->grants->toCollection()
                ->map(fn ($grant): array => [
                    'kind' => $grant->kind->value,
                    'role' => $grant->role,
                    'quantity' => $grant->quantity,
                ])
                ->all(),
            // What it cost and whether it is settled — Commerce's, through
            // the `registration.mine.show` slot. This module knows the row
            // is the reader's, having just read it through the own-row
            // Query; Commerce knows what was charged for it. Neither reads
            // the other's tables (ADR-0004).
            'slots' => $this->slots->for('registration.mine.show', [
                'registrationId' => $model->getKey(),
            ])
                ->map(fn (array $entry): array => [
                    'module' => $entry['module'],
                    'component' => $entry['component'],
                    'props' => $entry['props'],
                ])
                ->all(),
        ]);
    }

    /**
     * The type and this module's own event summary come eager-loaded with
     * the rows (`MyRegistrationsQuery`), so a page costs two keyed reads
     * however long the list. The summary's slug travels with its name so
     * the page can link the event (Task 17c); a registration whose summary
     * has not arrived renders the name fallback with no link.
     *
     * @param  Collection<int, Registration>  $registrations
     * @return array<int, array<string, mixed>>
     */
    private function present(Collection $registrations): array
    {
        return $registrations
            ->map(fn (Registration $registration): array => MyRegistrationData::ofModel(
                $registration,
                $registration->eventSummary?->name,
                $registration->registrationType?->name,
                $registration->eventSummary?->slug,
            )->toArray())
            ->all();
    }
}
