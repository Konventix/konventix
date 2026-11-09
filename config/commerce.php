<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Waiting Room
    |--------------------------------------------------------------------------
    |
    | ADR-0047 point 5: the door a rush stands behind. `store` picks which
    | WaitingRoomStore implementation CommerceServiceProvider::
    | registerBindings() binds — `redis` in every real environment,
    | `array` only for the test suite (phpunit.xml sets WAITING_ROOM_STORE
    | to it), where the in-memory ArrayWaitingRoomStore singleton is
    | test-only and must never be bound in production. `connection` names
    | the Redis connection in config/database.php — its own database
    | (REDIS_WAITING_ROOM_DB), separate from cache and sessions, so a
    | flush of one never drops the other.
    |
    | The caps on new tickets (#133): `client_cap` per browser — the signed
    | `wr_client` cookie — is the real limit. `ip_cap` is only a ceiling,
    | charged for cookie-less arrivals and each browser's first ticket of
    | the hour, sized for a LAN party behind one NAT address: about twice
    | the attendees behind it (phones and PCs, private windows). Both count
    | per brand in a fixed one-hour window from the first arrival. Every
    | browser window is opened by a network charge, so the effective bound
    | per address is `ip_cap × client_cap` new tickets an hour (200 × 5 =
    | 1,000 by default) — size the ceiling with that product in mind. A zero or
    | non-numeric value falls back to the default in code, as the sweeps
    | below do, because a zero cap would refuse every visitor.
    |
    */

    'waiting_room' => [
        'store' => env('WAITING_ROOM_STORE', 'redis'),
        'connection' => 'waiting-room',
        'client_cap' => (int) env('WAITING_ROOM_CLIENT_CAP', 5),
        'ip_cap' => (int) env('WAITING_ROOM_IP_CAP', 200),
    ],

    /*
    |--------------------------------------------------------------------------
    | PSP Webhooks
    |--------------------------------------------------------------------------
    |
    | #178: `rate_limit` is how many webhook calls one provider may receive
    | from one source address per minute (`WebhookThrottle`). It is a ceiling
    | on abuse and never a shaper of PSP traffic: a provider replaying a
    | backlog must not be turned away, so raise it rather than lower it. A
    | zero or non-numeric value falls back to the default of 120 in code.
    |
    */

    'webhooks' => [
        'rate_limit' => (int) env('COMMERCE_WEBHOOK_RATE_LIMIT', 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | #535: `webhook_overdue_minutes` is how old a hosted payment must be
    | before `payments_awaiting_webhook` counts it. A Stripe session lives 31
    | minutes (`StripeSettlementAdapter::CHECKOUT_SESSION_MINUTES`) and Stripe
    | then sends `checkout.session.expired`, so 45 leaves about 15 minutes
    | for that delivery. The 45 assume Stripe's session: an instance taking
    | Mollie or Unzer, whose hosted payments can stay open longer, should raise
    | it accordingly. Younger payments are checkouts still in progress or
    | abandoned, not broken delivery. A zero or non-numeric value falls back
    | to 45 in code. From that age a payment counts for another 75 minutes
    | (`CommerceGauges::AWAITING_WEBHOOK_WINDOW_MINUTES`: the 60-minute
    | checkout grace plus one 15-minute cart sweep, #560); raising this value
    | moves that window, it does not shrink it.
    |
    */

    'metrics' => [
        'webhook_overdue_minutes' => (int) env('COMMERCE_WEBHOOK_OVERDUE_MINUTES', 45),
    ],

    /*
    |--------------------------------------------------------------------------
    | Expiry Sweeps
    |--------------------------------------------------------------------------
    |
    | #231: before `commerce:expire-carts` or
    | `commerce:expire-registration-orders` cancels an order whose hosted
    | payment is still open, it asks the PSP whether that session was paid
    | after all. Two limits keep that question from becoming its own outage.
    |
    | `probe_budget` caps the provider calls one sweep run may make. Beyond
    | it the run stops asking and simply leaves those orders for the next
    | run — a fifteen-minute delay in releasing a seat, instead of a
    | scheduled command making hundreds of sequential HTTP calls while a
    | provider is slow. Only a question that could have cost a call spends
    | budget: a provider that cannot be asked about a payment at all answers
    | locally and for free.
    |
    | **A zero in any of the three falls back to the default here.** A zero
    | budget is not "stop probing",
    | it is "leave every order unasked", and an unasked order reaches no
    | release valve — so a zero would stop the sweeps cancelling anything at
    | all, silently and for ever. A zero grace puts the deadline at the
    | payment window's own end, which is past by construction, so the valve
    | would fire on the first run. A non-numeric value casts to zero through
    | `env()` and lands in the same place, which is why the fallback is in the
    | code and not only in this comment. Probing cannot be switched off from
    | here.
    |
    | `unknown_payment_grace_hours` is the release valve for a provider that
    | cannot be *reached*. An order whose PSP stays silent would otherwise
    | hold its seat, its quota and its stock for as long as the outage lasts,
    | so past this age it is cancelled anyway and an operator is told. That
    | is safe because the money, if it did move, is found by
    | `commerce:reconcile-payments` and recorded as unapplied money
    | (ADR-0057 point 9), which the console shows and can refund (#6).
    |
    | `in_flight_grace_days` is the separate, much longer horizon for a
    | provider that *answers* — with "the money is on its way". SEPA direct
    | debit and bank transfer take banking days, so the hours above would
    | cancel exactly the payments the sweep's PSP question exists to
    | protect. A fortnight is longer than any of those methods takes; past
    | it the order is called off and an operator is told.
    |
    | An order the run never asked about (budget spent) reaches neither
    | valve: not asking is not an answer.
    |
    */

    'sweeps' => [
        'probe_budget' => (int) env('COMMERCE_SWEEP_PROBE_BUDGET', 50),
        'unknown_payment_grace_hours' => (int) env('COMMERCE_UNKNOWN_PAYMENT_GRACE_HOURS', 24),
        'in_flight_grace_days' => (int) env('COMMERCE_IN_FLIGHT_GRACE_DAYS', 14),
    ],

    /*
    |--------------------------------------------------------------------------
    | PSP Timeouts
    |--------------------------------------------------------------------------
    |
    | 0.24.0 (spec §7): every call to Stripe, Mollie and Unzer gives up after
    | `connect` seconds without a connection and `total` seconds overall, and
    | a failed network attempt is tried `retries` more times — the SDKs'
    | own defaults let one call hang for over a minute (`PspTimeouts`).
    |
    | Unzer never retries whatever this says: its SDK sends no idempotency
    | key, so a second attempt at a refund could pay it out twice. Stripe and
    | Mollie retry under the same key as the first attempt.
    |
    | A zero or non-numeric timeout falls back to the default, because cURL
    | reads zero as "wait 300 s" or "wait for ever". Zero retries is honoured.
    |
    */

    'psp_timeouts' => [
        'connect' => (int) env('COMMERCE_PSP_CONNECT_TIMEOUT', 5),
        'total' => (int) env('COMMERCE_PSP_TIMEOUT', 15),
        'retries' => (int) env('COMMERCE_PSP_RETRIES', 1),
    ],

    /*
    |--------------------------------------------------------------------------
    | Unzer: a server error on a cancellation is an unclear outcome (#749)
    |--------------------------------------------------------------------------
    |
    | The Unzer SDK hides the HTTP status. An answer with an error body and a
    | 5xx status used to count as "Unzer refused": the token's money limit came
    | back and a retry was allowed, although the cancellation may have been
    | carried out. On, such an answer (status 500 or above, or 408) is an
    | unclear outcome: the room stays held and nothing is retried. Off (default)
    | keeps the old reading. Switch it on once Unzer has said what its server
    | errors mean (see the questions on #749).
    |
    */

    'unzer' => [
        'server_error_is_unclear' => (bool) env('COMMERCE_UNZER_SERVER_ERROR_IS_UNCLEAR', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Refunds: a reduction nobody's ledger covers waits for a person (#749)
    |--------------------------------------------------------------------------
    |
    | A refund from a registration reduction made by a person or the system has
    | no token ledger behind it. Off (default) is the behaviour of 0.42: after an
    | unclear outcome, replaying the event by hand asks the provider again. On,
    | the attempt is recorded before the provider is asked and a second attempt
    | at the same reduction is refused as unclear until a person has looked at
    | the provider's dashboard and settled it (`commerce:refund-attempts`).
    |
    */

    'refunds' => [
        'guard_unkeyed_reductions' => (bool) env('COMMERCE_GUARD_UNKEYED_REDUCTIONS', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Release of archived invoice documents (#699)
    |--------------------------------------------------------------------------
    |
    | OFF by default, and a second gate beside the retention rule: the release
    | deletes the archived PDF of an invoice or credit note once ten years
    | have run from the end of the calendar year of issue (§147 AO, ADR-0031).
    | It never runs earlier than that, whatever period a rule names. Switch it
    | on only after the open questions in docs/data-retention.md are answered
    | and `php artisan compliance:retention-report --category=commerce.invoice-documents`
    | shows what you expect. The invoice row, its number, amounts and sha256
    | stay.
    |
    */

    'invoice_release' => [
        'enabled' => (bool) env('COMMERCE_INVOICE_RELEASE_ENABLED', false),
    ],

];
