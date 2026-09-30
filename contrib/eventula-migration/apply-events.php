<?php

declare(strict_types=1);

/**
 * Legt die Eventula-Events, ihre Ticketarten und ihren Ort in Konventix an. Laeuft im
 * Web-Pod:
 *
 *     kubectl exec <pod> -- php artisan tinker /tmp/apply-events.php > map/events.tsv
 *
 * Idempotent auf `brand + slug` (Event, Ort) und `event + name` (Ticketart).
 * Nach stdout gehen drei Arten Zuordnung — `venue`, `event` und `type`, je
 * `<TAB> legacy_id <TAB> ULID` —, alles andere nach stderr.
 */

use Illuminate\Support\Facades\DB;
use Konventix\Event\Actions\AssignVenue;
use Konventix\Event\Actions\CreateVenue;
use Konventix\Event\Data\VenueData;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Enums\EventVisibility;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\PriceDeclarationData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PriceDisplay;
use Konventix\Registration\Enums\RegistrationApproval;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Enums\TaxClass;
use Konventix\Registration\Models\RegistrationType;
use Spatie\LaravelData\DataCollection;

$payload = getenv('PAYLOAD') ?: '/tmp/events.ndjson';
$brandSlug = getenv('BRAND') ?: 'sxlan';

// ADR-0027: Eventzeiten sind Wanduhrzeit. Eventula hat keine Zeitzone
// gespeichert, weil es nie eine andere gab.
$timezone = getenv('TIMEZONE') ?: 'Europe/Berlin';

$brand = Brand::query()->where('slug', $brandSlug)->firstOrFail();

$counts = [
    'events' => 0, 'events_existing' => 0, 'types' => 0, 'types_existing' => 0,
    'venues' => 0, 'venues_existing' => 0, 'assigned' => 0,
];

// Ein Ort wird von allen Events geteilt; einmal aufgeloest, danach aus dem
// Zwischenspeicher, damit die Zuordnungszeile nur einmal erscheint.
$venues = [];

// Ueber die Actions der Konsole, nicht per Model::create: `VenueCreated` und
// `VenueAssigned` sollen so entstehen, als haette jemand den Ort angelegt
// und zugewiesen.
$venueFor = function (array $data) use ($brand, &$venues, &$counts): Venue {
    if (isset($venues[$data['slug']])) {
        return $venues[$data['slug']];
    }

    $venue = Venue::query()->where('slug', $data['slug'])->first();

    if ($venue === null) {
        $venue = app(CreateVenue::class)->handle($brand->getKey(), new VenueData(
            name: $data['name'],
            addressLine1: $data['address_line1'],
            addressLine2: $data['address_line2'],
            postalCode: $data['postal_code'],
            city: $data['city'],
            countryCode: $data['country_code'],
            latitude: null,
            longitude: null,
            accessNotes: null,
            slug: $data['slug'],
        ));
        $counts['venues']++;
        printf("venue\t%d\t%s\t%s\tcreated\n", $data['legacy_id'], $venue->id, $venue->slug);
    } else {
        $counts['venues_existing']++;
        printf("venue\t%d\t%s\t%s\texisting\n", $data['legacy_id'], $venue->id, $venue->slug);
    }

    return $venues[$data['slug']] = $venue;
};

app(BrandContext::class)->withBrand($brand, function () use ($payload, $timezone, $venueFor, &$counts): void {
    $handle = fopen($payload, 'rb');

    while (($line = fgets($handle)) !== false) {
        if (trim($line) === '') {
            continue;
        }

        $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $concluded = $row['state'] === 'concluded';

        DB::transaction(function () use ($row, $timezone, $concluded, $venueFor, &$counts): void {
            // Der Brand-Scope macht den Slug hier eindeutig; brand_id stempelt
            // der BelongsToBrand-Hook (ADR-0010).
            $event = Event::query()->where('slug', $row['slug'])->first();

            if ($event === null) {
                $event = Event::create([
                    'name' => $row['name'],
                    'slug' => $row['slug'],
                    'description' => $row['description'],
                    'starts_at' => $row['starts_at'],
                    'ends_at' => $row['ends_at'],
                    'timezone' => $timezone,
                    'state' => $concluded ? EventLifecycleState::Concluded : EventLifecycleState::Published,
                    // Auch das laufende Event kommt unlisted herein. Erst der
                    // Handgriff aus dem Runbook stellt SX31 oeffentlich —
                    // nichts soll sichtbar werden, bevor es jemand angesehen
                    // hat.
                    'visibility' => EventVisibility::Unlisted,
                    'published_at' => $row['starts_at'],
                    'concluded_at' => $concluded ? $row['ends_at'] : null,
                ]);
                $counts['events']++;
                printf("event\t%d\t%s\t%s\tcreated\n", $row['legacy_id'], $event->id, $event->slug);
            } else {
                $counts['events_existing']++;
                printf("event\t%d\t%s\t%s\texisting\n", $row['legacy_id'], $event->id, $event->slug);
            }

            // Eventula kennt genau einen Ort je Event, also ist er der
            // primaere. Schon zugewiesen heisst: nichts tun, auch keinen
            // zweiten `VenueAssigned`.
            if ($row['venue'] !== null) {
                $venue = $venueFor($row['venue']);

                if (! $event->venues()->whereKey($venue->getKey())->exists()) {
                    app(AssignVenue::class)->handle($event, $venue, isPrimary: true);
                    $counts['assigned']++;
                }
            }

            foreach ($row['types'] as $type) {
                $existing = RegistrationType::query()
                    ->where('event_id', $event->getKey())
                    ->where('name', $type['name'])
                    ->first();

                if ($existing !== null) {
                    $counts['types_existing']++;
                    printf("type\t%d\t%s\t%s\texisting\n", $type['legacy_id'], $existing->id, $type['name']);

                    continue;
                }

                $registrationType = RegistrationType::create([
                    'event_id' => $event->getKey(),
                    'name' => $type['name'],
                    // `link` statt `public`: die Historie soll auffindbar
                    // sein, wenn jemand sie verlinkt, aber in keiner
                    // Verkaufsliste stehen. SX31 wird von Hand oeffentlich
                    // gestellt.
                    'visibility' => RegistrationVisibility::Link,
                    'approval' => RegistrationApproval::None,
                    // Der Kern: `external` heisst, dass diese Anmeldung
                    // anderswo abgerechnet wurde. Ueber die Ereigniskette
                    // entsteht damit keine Commerce-Bestellung und keine
                    // Rechnungsnummer fuer Umsaetze aus 2022-2026 (#295).
                    'settlement' => RegistrationSettlement::External,
                    'confirmation_gate' => ConfirmationGate::OnSubmit,
                    // "+1 Tisch" ist ein Ausruestungsplatz, kein Einlass: ohne
                    // Grant entstuende je Kauf ein zweiter Teilnehmer. Der
                    // Platz-Grant kommt in der Konsole (Runbook 2.5).
                    'grants' => new DataCollection(GrantData::class, $type['admission'] ? [
                        new GrantData(kind: GrantKind::Admission, role: 'participant', quantity: 1),
                    ] : []),
                    // Brutto == Netto, weil der Betreiber Kleinunternehmer
                    // nach §19 UStG ist (Entscheidung 22.09.2026): die
                    // Rechnung traegt keine Umsatzsteuerzeile, der
                    // Eventula-Preis geht unveraendert durch (ADR-0030).
                    'price_declaration' => new PriceDeclarationData(
                        unitAmountNet: $type['unit_amount_net'],
                        taxClass: TaxClass::Standard,
                        display: PriceDisplay::Gross,
                    ),
                    'max_quantity_per_registration' => $type['max_per_registration'],
                    'sales_start' => $type['sales_start'],
                    'sales_end' => $type['sales_end'],
                ]);

                $counts['types']++;
                printf("type\t%d\t%s\t%s\tcreated\n", $type['legacy_id'], $registrationType->id, $type['name']);
            }
        });
    }

    fclose($handle);
});

fwrite(STDERR, sprintf(
    "%d Events angelegt (%d vorhanden), %d Ticketarten angelegt (%d vorhanden), "
    ."%d Orte angelegt (%d vorhanden), %d Ortszuweisungen\n",
    $counts['events'], $counts['events_existing'], $counts['types'], $counts['types_existing'],
    $counts['venues'], $counts['venues_existing'], $counts['assigned'],
));
