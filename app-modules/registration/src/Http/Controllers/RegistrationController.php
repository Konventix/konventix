<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Registration\Actions\JoinWaitlist;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Consent\RegistrationConsentSlots;
use Konventix\Registration\Coupons\RegistrationCouponCodes;
use Konventix\Registration\Data\RegistrationFormData;
use Konventix\Registration\Data\SubmitRegistrationData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Exceptions\QuotaExhaustedException;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Offers\InvitationReach;
use Konventix\Registration\Queries\ReachableRegistrationTypeQuery;
use PDOException;

/**
 * The public registration flow (SPEC.md, TODO.md "Add the public
 * registration form"). Translates HTTP to `Data`/`Actions` and back —
 * business logic lives entirely in `SubmitRegistration`.
 *
 * Both routes require an authenticated account (D-REG-08 —
 * `docs/inventory/decision-log.md` Round 5); see `routes/web/registration.php`.
 * Reads go through `ReachableRegistrationTypeQuery`, writes through the
 * dispatcher (ADR-0015 step 2 §2.3).
 */
final class RegistrationController
{
    public function show(Request $request, string $event_ulid, RegistrationType $type, ActionDispatcher $dispatcher): Response
    {
        $invite = $request->string('invite')->toString() ?: null;
        $type = $this->reachable($dispatcher, $event_ulid, $type, $invite);

        return Inertia::render('registration/Register', [
            ...RegistrationFormData::pageProps($type),
            'inviteToken' => $invite,
            // ADR-0066 §6.2, §7.1: this page's own extension point. The
            // slot is declared here — a page owns the places other modules
            // may add to — and Compliance fills it with the legal texts this
            // registration is under, resolved from a context of scalars this
            // module builds and never interprets. Registration never learns
            // that a policy exists (ADR-0004).
            'consentSlots' => app(RegistrationConsentSlots::class)->contributions($type),
            'couponSlots' => $this->couponSlots($type, $invite),
        ]);
    }

    /**
     * The form's coupon preview (coupons spec §6, #440): what the typed codes
     * would take off this type, written nowhere. Invoice-settled types only —
     * every other type takes its codes in the cart — and throttled by
     * Commerce's `coupon-apply` limiter on the route.
     */
    public function previewCoupons(Request $request, string $event_ulid, RegistrationType $type, ActionDispatcher $dispatcher): JsonResponse
    {
        $type = $this->reachable($dispatcher, $event_ulid, $type, $request->string('inviteToken')->toString() ?: null);

        abort_unless(RegistrationCouponCodes::appliesTo($type), 404);

        $validated = $request->validate([
            'couponCodes' => ['required', 'array', 'min:1', 'max:'.RegistrationCouponCodes::MAX_CODES],
            'couponCodes.*' => ['string', 'max:64'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:'.$type->maxQuantityPerRegistration()],
        ]);

        return response()->json(RegistrationCouponCodes::quote(
            $type,
            (string) auth()->id(),
            array_values($validated['couponCodes']),
            (int) ($validated['quantity'] ?? 1),
        )->toArray());
    }

    public function store(
        Request $request,
        string $event_ulid,
        RegistrationType $type,
        SubmitRegistrationData $data,
        ActionDispatcher $dispatcher,
    ): RedirectResponse {
        $invite = $request->string('inviteToken')->toString() ?: null;
        $type = $this->reachable($dispatcher, $event_ulid, $type, $invite);

        // The `auth` middleware guarantees a logged-in user (D-REG-08);
        // auth()->id() is typed int|string|null generically because the
        // contract does not know every guard uses ULID string keys.
        $registrantUserId = (string) auth()->id();

        try {
            /** @var Registration $registration */
            $registration = $dispatcher->dispatch(SubmitRegistration::class, $type, $registrantUserId, $data, invitationToken: $invite);
        } catch (QuotaExhaustedException) {
            // D-REG-12: an exhausted quota queues the whole submission
            // instead of failing it — a second dispatch, the submission's
            // transaction has rolled back by now.
            $dispatcher->dispatch(JoinWaitlist::class, $type, $registrantUserId, $data);

            Inertia::flash('toast', ['type' => 'info', 'message' => __('This registration is currently full — you are on the waitlist and will be notified when a spot opens.')]);

            return $this->waitlistLanding($type);
        } catch (DeadlockException|QueryException $exception) {
            // ADR-0090 point 5 (#612, design §6.3): taking a whole row can
            // meet a deadlock or a serialisation failure. The database
            // aborted the submission, nothing was written, and no retry in
            // place is possible (the synchronous listeners already ran) — the
            // buyer submits again. Anything else, or any other type, is a
            // real failure.
            if (! $type->isRowTicket() || ! self::isConcurrencyFailure($exception)) {
                throw $exception;
            }

            throw ValidationException::withMessages([
                'quantity' => __('The row could not be reserved — please try again.'),
            ]);
        }

        // ADR-0080: an instant settlement always lands in the registrant's
        // cart (ADR-0047 point 3 without its feature condition) — send them
        // there to check out. `commerce.cart.show` is Commerce's own route;
        // Route::has() keeps this module free of any import from it.
        if (
            $type->settlement === RegistrationSettlement::Instant
            && $this->settlementRequested($type, $registration)
            && Route::has('commerce.cart.show')
        ) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Added to your cart — check out when you are ready.')]);

            return to_route('commerce.cart.show');
        }

        // Everything else — free, invoice-settled, external, or an instant
        // type whose settlement request waits for approval — is done for
        // now, and the registrant's own record is the page that says what
        // happens next (Commerce's `registration.mine.show` slot renders
        // the invoice or the cart line once one exists). Never back to the
        // form: a successful submit leaves the page it was submitted from.
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Registration submitted.')]);

        return to_route('registration.mine.show', ['registration' => $registration->getKey()]);
    }

    /** A deadlock (`40P01`) or a serialisation failure (`40001`). */
    private static function isConcurrencyFailure(PDOException $exception): bool
    {
        $code = (string) $exception->getCode();

        return $exception instanceof DeadlockException
            || $code === '40P01'
            || $code === '40001'
            || str_contains($exception->getMessage(), 'deadlock detected')
            || str_contains($exception->getMessage(), 'could not serialize access');
    }

    /**
     * Where a waitlisted submission lands (D-REG-12). `/my/registrations`
     * lists `Registration` rows only, and a `WaitlistEntry` is not one, so
     * that page would answer "you have not registered for anything" to
     * someone who just queued. The event's landing page is the surface
     * that still shows the offer they queued for; its route and slug are
     * Event's, reached through this module's own `EventSummary` read model
     * (ADR-0004) — the type's `eventSummary` relation — and `Route::has()`,
     * as everywhere else here. Without a projected summary the list of
     * their registrations is the fallback — never the form they just
     * submitted.
     */
    private function waitlistLanding(RegistrationType $type): RedirectResponse
    {
        $slug = Route::has('event.show')
            ? $type->eventSummary()->value('slug')
            : null;

        if (is_string($slug) && $slug !== '') {
            return to_route('event.show', ['event' => $slug]);
        }

        return to_route('registration.mine.index');
    }

    /**
     * Whether this submission has already sent the registration's
     * settlement request out — so its money is now somewhere it can be
     * paid, the cart (ADR-0080) — and the registrant can therefore be taken
     * straight there.
     *
     * The confirmation gate (ADR-0005) does not decide *where* the money is
     * paid: `CreateOrderOnSettlementRequested` routes every `instant`
     * settlement into the cart (ADR-0080), whatever the gate. It decides *when* the
     * settlement request goes out, and so whether a cart line or an order
     * exists yet at the moment this response is written. Per gate, for
     * `settlement: instant`:
     *
     * - `on_payment` — `SubmitRegistration` emits the settlement request at
     *   submission (nothing can confirm before the money is payable), so the
     *   line or order exists: payable now, redirect to the cart.
     * - `on_submit` with `approval: none` — `SubmitRegistration` confirms in
     *   the same transaction and `ConfirmRegistration` emits the request, so
     *   the line or order exists too: payable now, same redirect. This is
     *   the case the operator hit on dev — the line was created and nothing
     *   ever said so (#210).
     * - `on_submit` with `approval: required` — approval is a precondition,
     *   nothing confirms yet, no request went out and nothing is payable:
     *   the registrant's own record (`registration.mine.show`).
     * - `on_approval` — the request goes out when an organizer approves and
     *   `ConfirmRegistration` runs, which is not now: the registrant's own
     *   record as well. They reach the cart from there once
     *   the line exists (Commerce's `registration.mine.show` slot
     *   renders it).
     *
     * Expressed as the state the two emission points leave behind rather
     * than as a second copy of their gate arithmetic: a confirmed
     * registration has been through `ConfirmRegistration`, and an
     * `on_payment` one was served by `SubmitRegistration` itself.
     */
    private function settlementRequested(RegistrationType $type, Registration $registration): bool
    {
        return $type->confirmation_gate === ConfirmationGate::OnPayment
            || $registration->status === RegistrationStatus::Confirmed;
    }

    /**
     * The page's authorized read (addendum §2.3, R12). The route binding has
     * already answered 404 for an unknown id — before the consent and
     * waiting-room gates, as it always did — and the form has been
     * validated; `ReachableRegistrationTypeQuery` reads the type under the
     * event in the URL (404 otherwise), and the invitation proof decides a
     * non-public type (403, Round 6 D-COM-02). The burn-a-use enforcement
     * lives in `SubmitRegistration::guardVisibility()` under lock.
     */
    private function reachable(ActionDispatcher $dispatcher, string $eventUlid, RegistrationType $type, ?string $invite): RegistrationType
    {
        $reachable = $dispatcher->query(ReachableRegistrationTypeQuery::class, $eventUlid, (string) $type->getKey())->firstOrFail();

        abort_unless(InvitationReach::allows($reachable, $invite), 403);

        return $reachable;
    }

    /**
     * This page's `registration.coupons` slot (coupons spec §6, #440): the
     * code field and "Available for you", contributed by Commerce. The
     * context is scalars this module builds; what comes back is rendered by
     * component name and never interpreted (ADR-0004).
     *
     * @return list<array{module: string, component: string, props: array<string, mixed>}>
     */
    private function couponSlots(RegistrationType $type, ?string $invite): array
    {
        return array_values(app(SlotRegistry::class)->for('registration.coupons', [
            'brandId' => (string) $type->brand_id,
            'eventId' => (string) $type->event_id,
            'registrationTypeId' => (string) $type->getKey(),
            'settlement' => $type->settlement->value,
            'userId' => (string) auth()->id(),
            'previewUrl' => route('registration.coupon-preview', ['event_ulid' => $type->event_id, 'type' => $type->getKey()], false),
            'inviteToken' => $invite,
        ])->map(fn (array $entry): array => [
            'module' => $entry['module'],
            'component' => $entry['component'],
            'props' => $entry['props'],
        ])->all());
    }
}
