import {
    dashboard,
    row,
    stat,
    timeseries,
    prom,
    namespacePicker,
    textbox,
    thresholds,
} from './lib.mjs';

const J = 'job="$release", namespace="$namespace"';

export default dashboard({
    uid: 'konventix-sale',
    title: 'Konventix Sale',
    description:
        'Orders, payments, webhooks, coupons, the waiting room and seating, per brand. Source: konventix-poc contrib/observability (ADR-0059).',
    tags: ['konventix', 'sale'],
    variables: [
        namespacePicker(),
        textbox('release', 'konventix', 'Helm release'),
    ],
    refresh: '15s',
    from: 'now-1h',
    rows: [
        row('Right now', [
            stat(
                'Orders placed',
                [
                    prom(
                        `sum(increase(konventix_orders_total{${J}, outcome="placed"}[$__range]))`,
                    ),
                ],
                { description: 'In the selected range.' },
            ),
            stat('Orders paid', [
                prom(
                    `sum(increase(konventix_orders_total{${J}, outcome="paid"}[$__range]))`,
                ),
            ]),
            stat('Orders cancelled', [
                prom(
                    `sum(increase(konventix_orders_total{${J}, outcome="cancelled"}[$__range]))`,
                ),
            ]),
            stat(
                'Paid amount',
                [
                    prom(
                        `sum by (currency) (increase(konventix_order_paid_amount_cents_total{${J}}[$__range])) / 100`,
                        '{{currency}}',
                    ),
                ],
                { unit: 'currencyEUR', decimals: 2 },
            ),
            stat(
                'Payment failure rate',
                [
                    prom(
                        `sum(increase(konventix_payments_total{${J}, outcome="failed"}[$__range])) / sum(increase(konventix_payments_total{${J}, outcome=~"failed|received"}[$__range]))`,
                    ),
                ],
                {
                    unit: 'percentunit',
                    thresholds: thresholds(
                        'green',
                        [0.1, 'orange'],
                        [0.3, 'red'],
                    ),
                },
            ),
            stat('Payments pending', [
                prom(`sum(konventix_payments_pending{${J}})`),
            ]),
            stat(
                'Waiting room depth',
                [prom(`sum(konventix_waiting_room_depth{${J}})`)],
                {
                    thresholds: thresholds(
                        'green',
                        [100, 'orange'],
                        [1000, 'red'],
                    ),
                },
            ),
            stat(
                'Admissions per minute',
                [
                    prom(
                        `sum(rate(konventix_waiting_room_admissions_total{${J}}[5m])) * 60`,
                    ),
                ],
                { decimals: 0 },
            ),
        ]),
        row('Orders and payments', [
            timeseries('Orders per minute by outcome', [
                prom(
                    `sum by (brand, outcome) (rate(konventix_orders_total{${J}}[5m])) * 60`,
                    '{{brand}} {{outcome}}',
                ),
            ]),
            timeseries('Payments per minute by provider and outcome', [
                prom(
                    `sum by (provider, outcome) (rate(konventix_payments_total{${J}}[5m])) * 60`,
                    '{{provider}} {{outcome}}',
                ),
            ]),
            timeseries('Pending payments', [
                prom(`konventix_payments_pending{${J}}`, '{{brand}}'),
            ]),
            timeseries(
                'Paid amount per hour',
                [
                    prom(
                        `sum by (brand, currency) (increase(konventix_order_paid_amount_cents_total{${J}}[1h])) / 100`,
                        '{{brand}} {{currency}}',
                    ),
                ],
                { unit: 'currencyEUR' },
            ),
        ]),
        row('Deferred settlement', [
            timeseries(
                'Deferred orders open',
                [
                    prom(
                        `konventix_deferred_orders_open{${J}}`,
                        '{{brand}} {{provider}}',
                    ),
                ],
                {
                    w: 12,
                    description:
                        'Bank transfer and pay-at-the-entrance orders waiting for a person to book the money (ADR-0071). No alert: an open transfer is console business, not an incident.',
                },
            ),
            timeseries(
                'Deferred orders overdue',
                [
                    prom(
                        `konventix_deferred_orders_overdue{${J}}`,
                        '{{brand}} {{provider}}',
                    ),
                ],
                {
                    w: 12,
                    description:
                        'Bank transfer orders past their due day. Shown, never enforced — nothing cancels them but a person.',
                },
            ),
        ]),
        row('Coupons', [
            stat(
                'Coupon uses',
                [
                    prom(
                        `sum(increase(konventix_coupon_redemptions_total{${J}, state="spent"}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'Redemptions that became spent — the order carrying the code was paid (ADR-0079).',
                },
            ),
            stat(
                'Uses given back',
                [
                    prom(
                        `sum(increase(konventix_coupon_redemptions_total{${J}, state="released"}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'Uses that came back: an order never paid, refunded in full or cancelled after a reversal, or a use an organiser gave back by hand. No alert: a released use is the lifecycle working.',
                },
            ),
            stat(
                'Discount granted',
                [
                    prom(
                        `sum by (currency) (increase(konventix_coupon_discount_gross_cents_total{${J}}[$__range])) / 100`,
                        '{{currency}}',
                    ),
                ],
                {
                    unit: 'currencyEUR',
                    decimals: 2,
                    description:
                        'Gross amount coupons took off spent redemptions in the selected range.',
                },
            ),
            timeseries(
                'Coupon redemptions per hour by state',
                [
                    prom(
                        `sum by (brand, state) (increase(konventix_coupon_redemptions_total{${J}}[1h]))`,
                        '{{brand}} {{state}}',
                    ),
                ],
                { w: 12 },
            ),
            timeseries(
                'Discount granted per hour',
                [
                    prom(
                        `sum by (brand, currency) (increase(konventix_coupon_discount_gross_cents_total{${J}}[1h])) / 100`,
                        '{{brand}} {{currency}}',
                    ),
                ],
                { w: 12, unit: 'currencyEUR' },
            ),
        ]),
        row('Webhooks', [
            timeseries('Webhooks per minute by provider and outcome', [
                prom(
                    `sum by (provider, outcome) (rate(konventix_payment_webhooks_total{${J}}[5m])) * 60`,
                    '{{provider}} {{outcome}}',
                ),
            ]),
            timeseries(
                'Webhook p95 duration',
                [
                    prom(
                        `histogram_quantile(0.95, sum by (le, provider) (rate(konventix_payment_webhook_duration_seconds_bucket{${J}}[5m])))`,
                        '{{provider}}',
                    ),
                ],
                { unit: 's' },
            ),
            timeseries(
                'Seconds since last webhook',
                [
                    prom(
                        `time() - konventix_payment_webhook_last_received_timestamp_seconds{${J}}`,
                        '{{provider}}',
                    ),
                ],
                {
                    unit: 's',
                    description:
                        'Context only: a quiet sale has long gaps. KonventixWebhookSilence watches the awaiting-webhook count below.',
                },
            ),
            timeseries(
                'Payments awaiting a webhook',
                [
                    prom(
                        `max by (provider) (konventix_payments_awaiting_webhook{${J}})`,
                        '{{provider}}',
                    ),
                ],
                {
                    description:
                        'Hosted payments overdue (webhook_overdue_minutes, 45 by default) with no webhook from the provider since they started, counted for 75 minutes after they became overdue; after that it is the cart sweep case (#560). Above zero for 5 minutes fires KonventixWebhookSilence.',
                },
            ),
            timeseries(
                'Stripe webhooks refused per hour by reason',
                [
                    prom(
                        `sum by (reason) (increase(konventix_stripe_webhook_rejected_total{${J}}[1h]))`,
                        '{{reason}}',
                    ),
                ],
                {
                    w: 24,
                    description:
                        'Each refusal also logs one warning (#268). secret_missing = no signing secret configured, every delivery is refused; signature_mismatch = the secret does not belong to this endpoint (rotated, or another environment); payload_invalid = not a Stripe event. Any refusal fires KonventixStripeWebhookRejected.',
                },
            ),
        ]),
        row('Messages', [
            timeseries(
                'Messages per minute by channel and outcome',
                [
                    prom(
                        `sum by (channel, outcome) (rate(konventix_messages_total{${J}}[5m])) * 60`,
                        '{{channel}} {{outcome}}',
                    ),
                ],
                {
                    w: 24,
                    description:
                        'failed is final; retry will be attempted again.',
                },
            ),
            timeseries(
                'Mail quota used',
                [
                    prom(
                        `konventix_mail_quota_used{${J}} / konventix_mail_quota_limit{${J}}`,
                        '{{brand}} {{window}}',
                    ),
                ],
                {
                    w: 12,
                    unit: 'percentunit',
                    max: 1,
                    description:
                        'Share of the hourly and daily sending quota already sent (config/messaging.php; brands on the default mailer share one count). KonventixMailQuotaExhausted fires at 100 % for 5 min.',
                },
            ),
            timeseries(
                'Mail held for quota per hour',
                [
                    prom(
                        `sum by (brand, window) (increase(konventix_mail_quota_held_total{${J}}[1h]))`,
                        '{{brand}} {{window}}',
                    ),
                ],
                {
                    w: 12,
                    description:
                        'Held, not lost: the flush sweep releases them when the window reopens.',
                },
            ),
            timeseries(
                'Bounces per hour by kind',
                [
                    prom(
                        `sum by (brand, kind) (increase(konventix_mail_bounces_total{${J}}[1h]))`,
                        '{{brand}} {{kind}}',
                    ),
                ],
                {
                    w: 12,
                    description:
                        'Bounces collected from the bounce mailbox and attributed to one of our deliveries (#562). A hard bounce suppresses the address at once, the third soft one within seven days too. KonventixHardBounceSpike fires above 20 hard bounces in 15 minutes for one brand.',
                },
            ),
            timeseries(
                'Bounce mailbox: mail handled per hour',
                [
                    prom(
                        `sum by (mailbox, outcome) (increase(konventix_mail_bounce_messages_total{${J}}[1h]))`,
                        '{{mailbox}} {{outcome}}',
                    ),
                ],
                {
                    w: 12,
                    description:
                        'Every mail the collector read, by what became of it (#562). A steady unattributed line means a relay rewrites the envelope sender or strips the +token (docs/operations.md "Bounce collection").',
                },
            ),
            timeseries(
                'Bounce collector: minutes since last clean pass',
                [
                    prom(
                        `(time() - konventix_mail_bounce_collector_last_success_timestamp_seconds{${J}}) / 60`,
                        '{{mailbox}}',
                    ),
                ],
                {
                    w: 12,
                    description:
                        'The collector runs every 5 minutes. KonventixBounceCollectorStale fires after 30 minutes; konventix_mail_bounce_collector_failures_total says why.',
                },
            ),
            timeseries(
                'Bounce collector: failures per hour by reason',
                [
                    prom(
                        `sum by (mailbox, reason) (increase(konventix_mail_bounce_collector_failures_total{${J}}[1h]))`,
                        '{{mailbox}} {{reason}}',
                    ),
                ],
                {
                    w: 12,
                    description:
                        'Why a pass ended early (connect, auth, folder, move) or a single mail could not be handled (other) (#562). Reasons only, never an address or a message.',
                },
            ),
        ]),
        row('Waiting room and stock', [
            timeseries('Waiting room depth', [
                prom(`konventix_waiting_room_depth{${J}}`, '{{brand}}'),
            ]),
            timeseries('Admissions per minute', [
                prom(
                    `sum by (brand) (rate(konventix_waiting_room_admissions_total{${J}}[5m])) * 60`,
                    '{{brand}}',
                ),
            ]),
            timeseries(
                'Tickets refused per minute by cap',
                [
                    prom(
                        `sum by (brand, cap) (rate(konventix_waiting_room_tickets_refused_total{${J}}[5m])) * 60`,
                        '{{brand}} {{cap}}',
                    ),
                ],
                {
                    description:
                        'client = one browser spent its hourly tickets (WAITING_ROOM_CLIENT_CAP); ip = cookie-less arrivals from one address hit the ceiling (WAITING_ROOM_IP_CAP). A steady ip line during a sale means a NAT is bigger than the ceiling — docs/operations.md "Waiting room caps".',
                },
            ),
            timeseries(
                'Seconds since last admission run',
                [
                    prom(
                        `time() - konventix_waiting_room_last_admission_timestamp_seconds{${J}}`,
                        '{{brand}}',
                    ),
                ],
                {
                    unit: 's',
                    description:
                        'KonventixWaitingRoomStuck fires at 180 s with a non-empty queue.',
                },
            ),
            timeseries('Carts expired and stock exhausted per hour', [
                prom(
                    `sum by (brand) (increase(konventix_carts_expired_total{${J}}[1h]))`,
                    '{{brand}} carts expired',
                ),
                prom(
                    `sum by (brand) (increase(konventix_stock_exhausted_total{${J}}[1h]))`,
                    '{{brand}} stock exhausted',
                ),
            ]),
            timeseries(
                'Fulfillment refusals per hour by reason',
                [
                    prom(
                        `sum by (brand, reason) (increase(konventix_fulfillment_refusals_total{${J}}[1h]))`,
                        '{{brand}} {{reason}}',
                    ),
                ],
                {
                    description:
                        'Products refused at the cart or the checkout for how they are handed over (ADR-0087): mixed (two ways in one cart), other_event, no_ticket (pickup at the event without a ticket), no_pickup_point (the event has none, or several), no_event, not_available. A run of no_pickup_point on the sale day is an organiser who has not drawn, or has drawn two, pickup points on the hall plan.',
                },
            ),
            timeseries(
                'Pickup lines per hour by outcome',
                [
                    prom(
                        `sum by (brand, outcome) (increase(konventix_pickup_lines_total{${J}}[1h]))`,
                        '{{brand}} {{outcome}}',
                    ),
                ],
                {
                    description:
                        'Goods lines of pickup orders moved on (D-COM-24): prepared by the packers, partial (some units handed over), handed_over (the last unit).',
                },
            ),
            timeseries(
                'Pickup reminders per hour by outcome',
                [
                    prom(
                        `sum by (brand, outcome) (increase(konventix_pickup_reminders_total{${J}}[1h]))`,
                        '{{brand}} {{outcome}}',
                    ),
                ],
                {
                    description:
                        'The day-before reminders to guests who still have goods to collect (D-COM-32): sent, refused (the guest has no address) and failed (the mail threw; tried again on the next quarter hour). A run of failed on the morning before an event is a mail pipeline that is down.',
                },
            ),
            stat(
                'Confirmed seats kept (range)',
                [
                    prom(
                        `sum(increase(konventix_confirmed_registrations_kept_total{${J}}[$__range]))`,
                    ),
                ],
                {
                    thresholds: thresholds('green', [1, 'orange']),
                    description:
                        "A cart line holding a confirmed registration's payment died and the registration was left standing rather than voided (#211, ADR-0057 point 5). Each one is a held seat with money still owed — the dunning ladder chases it, no alert fires for it.",
                },
            ),
            timeseries(
                'Confirmed seats kept per hour',
                [
                    prom(
                        `sum by (brand, trigger) (increase(konventix_confirmed_registrations_kept_total{${J}}[1h]))`,
                        '{{brand}} {{trigger}}',
                    ),
                ],
                {
                    description:
                        'trigger is cart_expired when the hold ran out and cart_line_removed when the buyer removed the line and let the undo window close (#219, #220); payment_window_expired and cancelled_unpaid mark a lapsed or organiser-cancelled order.',
                },
            ),
        ]),
        row('Seating', [
            stat(
                'Seat claims unplaced',
                [prom(`sum(konventix_resource_seat_claims_unplaced{${J}})`)],
                {
                    description:
                        'Confirmed registrations that have paid or been approved and still have not picked a place — someone cannot sit down, not a queue depth to average out.',
                    thresholds: thresholds('green', [5, 'orange'], [20, 'red']),
                },
            ),
            stat(
                'Places picked',
                [
                    prom(
                        `sum(increase(konventix_resource_bookings_total{${J}, outcome="confirmed"}[$__range]))`,
                    ),
                ],
                { description: 'Confirmed bookings in the selected range.' },
            ),
            stat(
                'Picks refused',
                [
                    prom(
                        `sum(increase(konventix_resource_bookings_total{${J}, outcome="refused"}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'Lost the race for a place; the registrant picks again.',
                },
            ),
            stat(
                'Refused rate',
                [
                    prom(
                        `sum(increase(konventix_resource_bookings_total{${J}, outcome="refused"}[$__range])) / sum(increase(konventix_resource_bookings_total{${J}, outcome=~"confirmed|refused"}[$__range]))`,
                    ),
                ],
                {
                    unit: 'percentunit',
                    thresholds: thresholds(
                        'green',
                        [0.1, 'orange'],
                        [0.3, 'red'],
                    ),
                },
            ),
            stat(
                'Seconds since hold sweep',
                [
                    prom(
                        `time() - konventix_resource_hold_sweep_last_run_timestamp_seconds{${J}}`,
                    ),
                ],
                {
                    unit: 's',
                    thresholds: thresholds(
                        'green',
                        [300, 'orange'],
                        [600, 'red'],
                    ),
                    description:
                        'KonventixResourceHoldSweepStale fires at 600 s.',
                },
            ),
            timeseries(
                'Seat claims unplaced',
                [
                    prom(
                        `konventix_resource_seat_claims_unplaced{${J}}`,
                        '{{brand}} {{event}}',
                    ),
                ],
                { w: 8 },
            ),
            timeseries(
                'Bookings per minute by outcome',
                [
                    prom(
                        `sum by (brand, outcome) (rate(konventix_resource_bookings_total{${J}}[5m])) * 60`,
                        '{{brand}} {{outcome}}',
                    ),
                ],
                { w: 8 },
            ),
            timeseries(
                'Plan saves per hour by outcome',
                [
                    prom(
                        `sum by (brand, outcome) (increase(konventix_resource_plan_saves_total{${J}}[1h]))`,
                        '{{brand}} {{outcome}}',
                    ),
                ],
                {
                    w: 8,
                    description:
                        'conflict, invalid and stale are refused saves; nothing was written.',
                },
            ),
            stat(
                'Seats placed per ticket',
                [
                    prom(
                        `sum(increase(konventix_resource_admission_seats_total{${J}, outcome="placed"}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'Bookings bound to one admission and confirmed (#292); a released one is a move, a give-up or a revocation.',
                },
            ),
            timeseries(
                'Seats per ticket per hour by outcome',
                [
                    prom(
                        `sum by (brand, outcome) (increase(konventix_resource_admission_seats_total{${J}}[1h]))`,
                        '{{brand}} {{outcome}}',
                    ),
                ],
                { w: 8 },
            ),
            stat(
                'Row tickets without a row',
                [
                    prom(
                        `sum(konventix_resource_row_claims_without_row{${J}})`,
                    ),
                ],
                {
                    description:
                        'Row tickets paid or awaiting a transfer whose row hold ran out while every fitting row was taken (ADR-0090, R1). KonventixRowTicketWithoutRow fires after five minutes; the organiser moves the row ticket or refunds it.',
                    thresholds: thresholds('green', [1, 'red']),
                },
            ),
            timeseries(
                'Row holds per hour by outcome',
                [
                    prom(
                        `sum by (brand, outcome) (increase(konventix_resource_row_holds_total{${J}}[1h]))`,
                        '{{brand}} {{outcome}}',
                    ),
                ],
                {
                    w: 8,
                    description:
                        'held at checkout, confirmed by the payment or the deferral, retaken after the hold ran out, expired by the sweep; none_free is a sold-out row ticket, lost_race a single ticket that won a place of a candidate row, deadlock a submission the buyer must retry.',
                },
            ),
            stat(
                'Row tickets without a seat',
                [prom(`sum(konventix_resource_row_holders_unpicked{${J}})`)],
                {
                    description:
                        'Tickets of row tickets nobody has picked a seat for, events not ended (D-RES-13). The reminders chase them seven days and one day before the event; nobody is assigned a seat and check-in is not blocked.',
                },
            ),
            stat(
                'Open row tickets',
                [prom(`sum(konventix_resource_row_tickets_pending{${J}})`)],
                {
                    description:
                        'Rows held without a clock for an approval, an unpaid transfer or invoice, or a payment at the entrance (ADR-0090, R8). Nothing cancels them; the organiser does by hand from the lists the pending tab links.',
                },
            ),
            stat(
                'Overdue row ticket transfers',
                [prom(`sum(konventix_resource_row_tickets_overdue{${J}})`)],
                {
                    description:
                        'Bank transfers of row tickets past their due day. They keep their whole row until an operator cancels the unpaid order.',
                    thresholds: thresholds('green', [1, 'orange']),
                },
            ),
            timeseries(
                'Open row tickets by reason',
                [
                    prom(
                        `sum by (brand, reason) (konventix_resource_row_tickets_pending{${J}})`,
                        '{{brand}} {{reason}}',
                    ),
                ],
                { w: 8 },
            ),
            timeseries(
                'Row-seat reminders per day by stage and outcome',
                [
                    prom(
                        `sum by (brand, stage, outcome) (increase(konventix_resource_row_reminders_total{${J}}[1d]))`,
                        '{{brand}} {{stage}} {{outcome}}',
                    ),
                ],
                {
                    w: 8,
                    description:
                        'sent to Messaging, refused (the person has no address; not retried), failed (the mail threw; the next quarter hour tries again). A run of failed on the morning before an event is a mail pipeline that is down.',
                },
            ),
            timeseries(
                'Row moves per hour by outcome',
                [
                    prom(
                        `sum by (brand, actor, outcome) (increase(konventix_resource_row_moves_total{${J}}[1h]))`,
                        '{{brand}} {{actor}} {{outcome}}',
                    ),
                ],
                {
                    w: 8,
                    description:
                        'A row ticket moved to another row: by the buyer (registrant) or the organiser (operator). moved maps the picks by position; refused broke a rule, busy met a row being booked, lost_race lost a place to a single ticket, quota_refused had no seats left for a larger row, deadlock failed every retry.',
                },
            ),
        ]),
        row('Holders and invites', [
            stat(
                'Tickets claimed',
                [
                    prom(
                        `sum(increase(konventix_admission_holder_changes_total{${J}, outcome="claimed"}[$__range]))`,
                    ),
                ],
                { description: 'Holders named through a claim link (#292).' },
            ),
            stat(
                'Tickets assigned',
                [
                    prom(
                        `sum(increase(konventix_admission_holder_changes_total{${J}, outcome="assigned"}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'Holders named directly: the buyer for themselves, or the desk.',
                },
            ),
            stat(
                'Hub admissions',
                [
                    prom(
                        `sum(increase(konventix_admission_hub_access_total{${J}, outcome="admitted"}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'Participants who got into the live hub (D-HUB-01).',
                },
            ),
            stat('Tickets taken back', [
                prom(
                    `sum(increase(konventix_admission_holder_changes_total{${J}, outcome="unassigned"}[$__range]))`,
                ),
            ]),
            stat('Invites sent', [
                prom(
                    `sum(increase(konventix_admission_claim_invites_total{${J}, outcome="sent"}[$__range]))`,
                ),
            ]),
            stat(
                'Invite mails failed',
                [
                    prom(
                        `sum(increase(konventix_admission_claim_invites_total{${J}, outcome="send_failed"}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'Messaging refused the mail; the link exists and the buyer was told to copy it. KonventixClaimInviteMailFailing pages when these outrun the sent ones.',
                    thresholds: thresholds('green', [1, 'orange']),
                },
            ),
            timeseries(
                'Holder changes per hour by outcome',
                [
                    prom(
                        `sum by (brand, outcome) (increase(konventix_admission_holder_changes_total{${J}}[1h]))`,
                        '{{brand}} {{outcome}}',
                    ),
                ],
                { w: 12 },
            ),
            timeseries(
                'Invites per hour by outcome',
                [
                    prom(
                        `sum by (brand, outcome) (increase(konventix_admission_claim_invites_total{${J}}[1h]))`,
                        '{{brand}} {{outcome}}',
                    ),
                ],
                { w: 12 },
            ),
            timeseries(
                'Hub access endings per hour',
                [
                    prom(
                        `sum by (brand, outcome) (increase(konventix_admission_hub_access_total{${J}, outcome!="admitted"}[1h]))`,
                        '{{brand}} {{outcome}}',
                    ),
                ],
                { w: 8 },
            ),
            stat(
                'Console check-ins',
                [
                    prom(
                        `sum(increase(konventix_admission_console_check_ins_total{${J}, outcome="in"}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'Guests checked in by name from the operator console (#329) instead of a door scan. A desk carrying the door is the shape of broken scanners or unreadable tickets.',
                },
            ),
            timeseries(
                'Console check-ins per hour by outcome',
                [
                    prom(
                        `sum by (brand, outcome) (increase(konventix_admission_console_check_ins_total{${J}}[1h]))`,
                        '{{brand}} {{outcome}}',
                    ),
                ],
                {
                    w: 12,
                    description:
                        "in and out are written rows; refused is a row the shared core rejected with the door's reason (revoked, wrong day, no re-entry).",
                },
            ),
            stat(
                'Check-ins cancelled',
                [
                    prom(
                        `sum(increase(konventix_admission_check_ins_cancelled_total{${J}}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'Door check-ins undone within five minutes (#328). A cluster at one gate is a scanner reading the wrong thing or staff scanning twice; not paged.',
                },
            ),
            timeseries(
                'Cancelled check-ins per hour',
                [
                    prom(
                        `sum by (brand) (increase(konventix_admission_check_ins_cancelled_total{${J}}[1h]))`,
                        '{{brand}}',
                    ),
                ],
                { w: 12 },
            ),
            timeseries(
                'Ticket locks per hour by outcome',
                [
                    prom(
                        `sum by (brand, outcome) (increase(konventix_admission_ticket_locks_total{${J}}[1h]))`,
                        '{{brand}} {{outcome}}',
                    ),
                ],
                {
                    w: 12,
                    description:
                        'Tickets locked by another module (a competition entry, a pickup order, ADR-0085) and how the locks ended: released by that module, revoked with the ticket, or refused because the ticket could no longer be locked. A run of refused is a holder change racing an entry.',
                },
            ),
        ]),
        row('Label stations', [
            stat(
                'Open label jobs',
                [
                    prom(
                        `sum(konventix_admission_label_jobs_open{${J}})`,
                    ),
                ],
                {
                    description:
                        'Labels waiting for a station right now (#655). They expire after thirty minutes; a number that stays above zero means the printers are not keeping up.',
                },
            ),
            stat(
                'Stations not printing',
                [
                    prom(
                        `sum(konventix_admission_label_stations_stalled{${J}})`,
                    ),
                ],
                {
                    description:
                        'Active label stations with open jobs whose printer reports stopped, or that have not been seen for three minutes. KonventixLabelStationStalled fires after five minutes; the Label stations tab names the station.',
                    thresholds: thresholds('green', [1, 'red']),
                },
            ),
            stat(
                'Labels printed',
                [
                    prom(
                        `sum(increase(konventix_admission_label_jobs_total{${J}, outcome="printed"}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'Label jobs the stations acknowledged in the selected range.',
                },
            ),
            stat(
                'Label print failures',
                [
                    prom(
                        `sum(increase(konventix_admission_label_jobs_total{${J}, outcome="failed"}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'Label jobs a station reported as failed in the selected range (printer stopped, out of labels, CUPS error). The console offers a reprint.',
                    thresholds: thresholds('green', [1, 'orange']),
                },
            ),
            timeseries(
                'Label jobs per hour by outcome',
                [
                    prom(
                        `sum by (brand, outcome) (increase(konventix_admission_label_jobs_total{${J}}[1h]))`,
                        '{{brand}} {{outcome}}',
                    ),
                ],
                { w: 12 },
            ),
            timeseries(
                'Open label jobs and stalled stations',
                [
                    prom(
                        `sum by (brand) (konventix_admission_label_jobs_open{${J}})`,
                        '{{brand}} open jobs',
                    ),
                    prom(
                        `sum by (brand, reason) (konventix_admission_label_stations_stalled{${J}})`,
                        '{{brand}} stalled: {{reason}}',
                    ),
                ],
                { w: 12 },
            ),
        ]),
        row('Badges and labels', [
            stat(
                'Labels issued',
                [
                    prom(
                        `sum(increase(konventix_admission_badges_issued_total{${J}, medium="label"}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'Labels a station printed and acknowledged, or the console sent again, in the selected range (#759). The ledger line per label.',
                },
            ),
            stat(
                'A6 badges issued',
                [
                    prom(
                        `sum(increase(konventix_admission_badges_issued_total{${J}, medium="a6"}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'A6 badges handed out by the entrance printer, the console, the batch print or a download in the selected range. The first download counts as issued.',
                },
            ),
            stat(
                'Reprints',
                [
                    prom(
                        `sum(increase(konventix_admission_badges_issued_total{${J}, reprint="yes"}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'Badges issued again for a ticket that already had one of the same medium. A run of them at one event is the shape of lost or damaged badges.',
                },
            ),
            timeseries(
                'Badges issued per hour by medium and route',
                [
                    prom(
                        `sum by (brand, medium, route) (increase(konventix_admission_badges_issued_total{${J}}[1h]))`,
                        '{{brand}} {{medium}} {{route}}',
                    ),
                ],
                { w: 12 },
            ),
        ]),
        row('Tickets and calendars', [
            stat(
                'Tickets rendered',
                [
                    prom(
                        `sum(increase(konventix_admission_tickets_rendered_total{${J}}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'Ticket PDF pages served in the selected range.',
                },
            ),
            stat('Calendar downloads', [
                prom(
                    `sum(increase(konventix_event_calendar_downloads_total{${J}}[$__range]))`,
                ),
            ]),
            stat(
                'Tokens superseded',
                [
                    prom(
                        `sum(increase(konventix_admission_tokens_superseded_total{${J}}[$__range]))`,
                    ),
                ],
                {
                    description:
                        'Scans refused for a nonce that was rotated since — reissues behaving as designed, not paged (ADR-0061).',
                },
            ),
            timeseries(
                'Tickets and calendars per hour',
                [
                    prom(
                        `sum by (brand) (increase(konventix_admission_tickets_rendered_total{${J}}[1h]))`,
                        '{{brand}} tickets',
                    ),
                    prom(
                        `sum by (brand) (increase(konventix_event_calendar_downloads_total{${J}}[1h]))`,
                        '{{brand}} calendars',
                    ),
                ],
                { w: 12 },
            ),
            timeseries(
                'Tokens superseded per hour by brand',
                [
                    prom(
                        `sum by (brand) (increase(konventix_admission_tokens_superseded_total{${J}}[1h]))`,
                        '{{brand}}',
                    ),
                ],
                { w: 12 },
            ),
        ]),
    ],
});
