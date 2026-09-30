<?php

declare(strict_types=1);

/**
 * Legt die Eventula-Verkaeufe in Konventix an: je Ticket eine bestaetigte
 * Anmeldung, je bezahltem Kauf eine Bestellung mit Eventula-Marker (#295)
 * und genau einer erfolgreichen Zahlung. Laeuft im Web-Pod:
 *
 *     kubectl exec <pod> -- php artisan tinker /tmp/apply-sales.php > map/sales.raw
 *
 * Warum nicht `SubmitRegistration`: dessen Waechter lehnen die Historie ab
 * (Arten sind `link`, Verkaufsfenster vorbei, Pflichttexte), und es stempelt
 * `now()`. Die Anmeldung wird deshalb direkt geschrieben, `RegistrationSubmitted`
 * von Hand gefeuert (Community und Competition projizieren daraus) und dann
 * ueber `ConfirmRegistration` bestaetigt — das stellt Einlaesse und
 * Platzansprueche aus und fordert fuer `external` keine Abrechnung an.
 * Bestellung, Zeilen und Zahlung sind direkte Schreibvorgaenge: so entsteht
 * kein `OrderPaid`, also keine Rechnungsnummer.
 *
 * Keine Mail: die beiden Mail-Listener werden in diesem Prozess abgemeldet,
 * und der Lauf bricht ab, wenn `messaging_messages` danach gewachsen ist.
 *
 * Idempotent: ein Kauf mit vorhandener Bestellung (`legacy_reference`) wird
 * uebersprungen; ein Ticket ohne Bestellung, wenn es schon so viele Anmeldungen
 * derselben Person auf derselben Art zum selben Zeitpunkt gibt, wie seine
 * `occurrence` sagt. Nach stdout: `ticket <TAB> eventula-id <TAB> Anmeldung
 * <TAB> Bestellung|- <TAB> created|existing`, alles andere nach stderr.
 */

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus as CommercePaymentStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Tax\TaxCalculator;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Registration\Actions\ConfirmRegistration;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Events\RegistrationSubmitted;
use Konventix\Registration\Listeners\MailOnRegistrationConfirmed;
use Konventix\Registration\Listeners\MailOnRegistrationSubmitted;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

$payload = getenv('PAYLOAD') ?: '/tmp/sales.ndjson';
$brandSlug = getenv('BRAND') ?: 'sxlan';

$brand = Brand::query()->where('slug', $brandSlug)->firstOrFail();

// §19 wie bei einer echten Bestellung aus dem Betreiber, nicht angenommen:
// derselbe TaxCalculator wie PlaceOrderFromCart (Runbook 2.1).
$smallBusiness = (bool) Operator::query()->firstOrFail()->small_business_scheme;

// Die Mail-Listener nur fuer diesen Prozess abmelden; der Web-Server und
// Horizon behalten ihre. Alles andere auf den beiden Events bleibt.
$dispatcher = app('events');
$raw = $dispatcher->getRawListeners();
$mailers = [MailOnRegistrationSubmitted::class, MailOnRegistrationConfirmed::class];

foreach ([RegistrationSubmitted::class, RegistrationConfirmed::class] as $eventClass) {
    $keep = $raw[$eventClass] ?? [];
    $dispatcher->forget($eventClass);

    foreach ($keep as $listener) {
        if (is_string($listener) && in_array($listener, $mailers, true)) {
            continue;
        }
        $dispatcher->listen($eventClass, $listener);
    }
}

foreach ([RegistrationSubmitted::class, RegistrationConfirmed::class] as $eventClass) {
    foreach ($dispatcher->getRawListeners()[$eventClass] ?? [] as $listener) {
        if (is_string($listener) && in_array($listener, $mailers, true)) {
            throw new RuntimeException("Mail-Listener {$listener} ist noch angemeldet");
        }
    }
}

$messagesBefore = DB::table('messaging_messages')->count();

$counts = [
    'orders' => 0, 'orders_existing' => 0, 'registrations' => 0,
    'registrations_existing' => 0, 'quota_units' => 0,
];

/**
 * Eine bestaetigte Anmeldung zum Zeitpunkt des Kaufs. `setTestNow` datiert
 * alles zurueck, was die Kette mit `now()` stempelt — `confirmed_at`, die
 * Einlaesse, den Platzanspruch, `created_at`.
 */
$register = function (array $ticket, string $at, bool $paid) use (&$counts): Registration {
    $type = RegistrationType::query()->findOrFail($ticket['type']);

    // Die Kontingente der Art ehrlich halten (SX31: "Sitzplaetze"). Ohne
    // Kapazitaetspruefung: die Tickets sind verkauft, ein zu kleines
    // Kontingent ist ein Befund fuer die Gegenpruefung, kein Abbruchgrund.
    foreach ($type->quotas()->lockForUpdate()->get() as $quota) {
        $quota->consume(1);
        $counts['quota_units']++;
    }

    // Eventula speichert UTC (Laravel-Standard): die ersten Check-ins liegen
    // in UTC 1-2 h vor Einlassbeginn, also in Ortszeit kurz danach. Schritt 1
    // uebernimmt `users.created_at` genauso unveraendert.
    Carbon::setTestNow(Carbon::parse($at, 'UTC'));

    try {
        $registration = Registration::create([
            'registration_type_id' => $type->id,
            'event_id' => $type->event_id,
            'registrant_user_id' => $ticket['holder'],
            'status' => RegistrationStatus::Submitted,
            'quantity' => 1,
            // Kein OrderPaid, also setzt niemand sonst `paid`.
            'payment_status' => $paid ? PaymentStatus::Paid : PaymentStatus::None,
            'organization_name' => null,
            'billing_recipient_name' => null,
            'billing_email' => null,
            'submitted_at' => now(),
        ]);
        $registration->setRelation('registrationType', $type);

        event(new RegistrationSubmitted(
            registrationId: $registration->id,
            registrationTypeId: $type->id,
            eventId: $type->event_id,
            brandId: $registration->brand_id,
            registrantUserId: $registration->registrant_user_id,
            settlement: $type->settlement->value,
            confirmationGate: $type->confirmation_gate->value,
            submittedAt: $registration->submitted_at->toIso8601String(),
        ));

        $registration = app(ConfirmRegistration::class)->handle($registration);
    } finally {
        Carbon::setTestNow();
    }

    $counts['registrations']++;

    return $registration;
};

app(BrandContext::class)->withBrand($brand, function () use ($payload, $brand, $smallBusiness, $register, &$counts): void {
    $handle = fopen($payload, 'rb');

    while (($line = fgets($handle)) !== false) {
        if (trim($line) === '') {
            continue;
        }

        $group = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($group, $brand, $smallBusiness, $register, &$counts): void {
            if ($group['kind'] === 'no_order') {
                $ticket = $group['tickets'][0];
                $at = Carbon::parse($group['at'], 'UTC');

                $existing = Registration::query()
                    ->where('registrant_user_id', $ticket['holder'])
                    ->where('registration_type_id', $ticket['type'])
                    ->where('submitted_at', $at)
                    ->orderBy('id')
                    ->get();

                if ($existing->count() >= $group['occurrence']) {
                    $counts['registrations_existing']++;
                    printf("ticket\t%d\t%s\t-\texisting\n", $ticket['ticket_id'], $existing[$group['occurrence'] - 1]->id);

                    return;
                }

                $registration = $register($ticket, $group['at'], paid: false);
                printf("ticket\t%d\t%s\t-\tcreated\n", $ticket['ticket_id'], $registration->id);

                return;
            }

            $reference = 'purchase:'.$group['purchase_id'];
            $order = Order::query()
                ->where('legacy_source', 'eventula')
                ->where('legacy_reference', $reference)
                ->first();

            if ($order !== null) {
                $counts['orders_existing']++;
                $lines = OrderLine::query()->where('order_id', $order->id)->orderBy('position')->get();

                foreach ($group['tickets'] as $index => $ticket) {
                    $counts['registrations_existing']++;
                    printf("ticket\t%d\t%s\t%s\texisting\n", $ticket['ticket_id'], $lines[$index]->settles_ref ?? '?', $order->id);
                }

                return;
            }

            $registrations = [];
            foreach ($group['tickets'] as $ticket) {
                $registrations[] = $register($ticket, $group['at'], paid: true);
            }

            $types = RegistrationType::query()
                ->whereIn('id', array_column($group['tickets'], 'type'))
                ->get()
                ->keyBy('id');

            $calculation = app(TaxCalculator::class)->calculate(
                lines: array_map(fn (array $ticket): array => [
                    'label' => $types[$ticket['type']]->name,
                    'quantity' => 1,
                    'unit_amount_net' => $ticket['unit_amount'],
                    'tax_class' => $types[$ticket['type']]->price_declaration->taxClass->value,
                ], $group['tickets']),
                operatorSmallBusinessScheme: $smallBusiness,
                billingVatId: null,
                billingCountryCode: null,
            );

            $paid = array_sum(array_map(fn (array $ticket): float => (float) $ticket['unit_amount'], $group['tickets']));
            if (abs((float) $calculation->totalGross - $paid) > 0.001) {
                throw new RuntimeException("{$reference}: brutto {$calculation->totalGross} statt {$paid} — §19-Schalter pruefen");
            }

            $at = Carbon::parse($group['at'], 'UTC');
            $cartId = (string) Str::ulid();

            $order = new Order([
                // Wie LegacyOrderTest: eine Eventula-Bestellung ist ein
                // abgeschlossener Warenkorb, keine Abrechnungsanforderung.
                'settles_type' => 'cart',
                'settles_id' => $cartId,
                'request_key' => $cartId,
                'payer_user_id' => $group['buyer'],
                'billing_party' => null,
                'status' => OrderStatus::Paid,
                'currency' => 'EUR',
                'total_net' => $calculation->totalNet,
                'total_tax' => $calculation->totalTax,
                'total_gross' => $calculation->totalGross,
                'tax_treatment' => $calculation->treatment,
                'price_display' => 'gross',
                'paid_at' => $at,
                'legacy_source' => 'eventula',
                'legacy_reference' => $reference,
            ]);
            $order->forceFill(['brand_id' => $brand->id, 'created_at' => $at, 'updated_at' => $at])->save();

            foreach ($calculation->lines as $index => $calculated) {
                $orderLine = new OrderLine([
                    'order_id' => $order->id,
                    'position' => $index + 1,
                    'label' => $calculated->label,
                    'settles_kind' => 'registration',
                    'settles_ref' => $registrations[$index]->id,
                    'quantity' => $calculated->quantity,
                    'unit_amount_net' => $calculated->unitAmountNet,
                    'tax_class' => $calculated->taxClass,
                    'tax_rate' => $calculated->taxRate,
                    'line_net' => $calculated->lineNet,
                    'line_tax' => $calculated->lineTax,
                    'line_gross' => $calculated->lineGross,
                ]);
                $orderLine->forceFill(['brand_id' => $brand->id, 'created_at' => $at, 'updated_at' => $at])->save();
            }

            $payment = new Payment([
                'order_id' => $order->id,
                'settlement_account_id' => null,
                'provider' => $group['provider'],
                'status' => CommercePaymentStatus::Succeeded,
                'amount' => $calculation->totalGross,
                'currency' => 'EUR',
                // NULL haelt ReconcilePayments und die Anbieter-Rueckfragen fern.
                'external_id' => null,
                'provider_transaction_id' => $group['transaction_id'],
                'received_at' => $at,
            ]);
            $payment->forceFill(['brand_id' => $brand->id, 'created_at' => $at, 'updated_at' => $at])->save();

            $counts['orders']++;
            foreach ($group['tickets'] as $index => $ticket) {
                printf("ticket\t%d\t%s\t%s\tcreated\n", $ticket['ticket_id'], $registrations[$index]->id, $order->id);
            }
        });
    }

    fclose($handle);
});

$messagesAfter = DB::table('messaging_messages')->count();

fwrite(STDERR, sprintf(
    "%d Bestellungen angelegt (%d vorhanden), %d Anmeldungen angelegt (%d vorhanden), "
    ."%d Kontingent-Einheiten, Nachrichten %d -> %d\n",
    $counts['orders'], $counts['orders_existing'], $counts['registrations'],
    $counts['registrations_existing'], $counts['quota_units'], $messagesBefore, $messagesAfter,
));

if ($messagesAfter !== $messagesBefore) {
    fwrite(STDERR, "ABBRUCH-BEFUND: Der Import hat Nachrichten erzeugt. Queue `messaging` anhalten und pruefen.\n");
    exit(1);
}
