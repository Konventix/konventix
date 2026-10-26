<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Operations;

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Illuminate\Support\Str;
use Konventix\Admission\Models\Admission;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Identity\Models\User;
use Konventix\Platform\Environment\InstanceVersion;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Support\Actions\AssignSupportRequest;
use Konventix\Support\Actions\MarkKnownIssue;
use Konventix\Support\Actions\MarkSupportRequestSeen;
use Konventix\Support\Actions\OpenSupportRequest;
use Konventix\Support\Actions\PostReporterReply;
use Konventix\Support\Actions\PostSupportMessage;
use Konventix\Support\Actions\SetExternalReference;
use Konventix\Support\Actions\TransitionSupportRequest;
use Konventix\Support\Data\SupportClientContextData;
use Konventix\Support\Data\SupportContextData;
use Konventix\Support\Data\SupportRequestInputData;
use Konventix\Support\Data\SupportViewportData;
use Konventix\Support\Data\SupportVisitData;
use Konventix\Support\Enums\MessageVisibility;
use Konventix\Support\Enums\SupportCategory;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Models\SupportRequest;

/**
 * Support on the demo brand: requests in every state but `received` (none
 * is left unseen, so `KonventixSupportUnseen` stays quiet on staging) and in
 * all five categories, filed on the brand by showcase accounts (members) and
 * by guests, with internal notes and external replies, a reporter's answer,
 * assignments, a known issue and an external reference. A request about the
 * floor or a purchase names what the other slices really seeded: the
 * reporter's own seat, the order that was refunded.
 *
 * Everything runs through Support's own Actions, the way the launcher and the
 * console drive them: `OpenSupportRequest` (with a hand-built context
 * snapshot, because the factory derives it from an HTTP request), the
 * transitions in the order the state table allows (`received → seen → …`),
 * `PostSupportMessage`, `PostReporterReply`, `AssignSupportRequest`,
 * `MarkKnownIssue` and `SetExternalReference`. The Actions' listeners run as
 * they do for a real report: receipts and updates reach the reporters' bells
 * and logs, and the operator notice goes to whoever the escalation reaches.
 * The escalation stages and groups themselves are operator-wide and never
 * touched (D-DEMO-06).
 *
 * Support's model is operator-wide (no `BelongsToBrand`): each request carries
 * the demo brand's id as provenance. Closed requests are young on purpose:
 * `support:purge-requests` deletes a closed one 180 days after `closed_at`,
 * and the oldest closure here is a few days old.
 *
 * Which events own which requests: Demo-LAN Live gets what happened at the
 * door and on the floor (check-in trouble, a seat problem, a result report),
 * Demo-LAN Vorverkauf the purchase trouble, and the brand a duplicate-account
 * request that ties to Identity's merge pair ({@see OperationsIdentity}).
 */
final class OperationsSupport
{
    private const string DESKTOP = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';

    private const string MOBILE = 'Mozilla/5.0 (Linux; Android 13; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36';

    public function __construct(private readonly OperationsStaff $staff) {}

    /**
     * What happened at Demo-LAN Live, on its first day and the morning after.
     */
    public function live(ShowcaseContext $context, ShowcaseEvent $event): void
    {
        $desk = $this->staff->desk($context);

        if ($desk === null) {
            $context->note('operations: support requests for the live event skipped, no support desk member.');

            return;
        }

        $slug = $event->event->slug;
        $start = $event->startsAt();
        $cap = $context->clock()->realNow()->subMinutes(5);
        $at = static fn (int $minutes): CarbonImmutable => $start->addMinutes($minutes)->greaterThan($cap) ? $cap : $start->addMinutes($minutes);
        $ago = static fn (int $minutes): CarbonImmutable => $context->clock()->realNow()->subMinutes($minutes);

        // 1. Check-in trouble, resolved within the hour. Anna asked to be told.
        $anna = $context->persona(Persona::Anna);
        $request = $this->open($context, [SupportCategory::Function], 'Am Einlass hat der Scanner meinen QR-Code erst beim dritten Versuch akzeptiert und mir dann „bereits eingecheckt“ angezeigt. Ich habe ungefähr eine Viertelstunde in der Schlange gestanden. Mein Ticket ist ein Sitzplatz-Ticket für die Demo-LAN Live.', $anna, null, true, $slug, '/events/'.$slug, 'event.show', $at(70));
        $this->seen($context, $request, $desk, $at(85));
        $this->assign($context, $request, $desk, $at(86));
        $this->note($context, $request, $desk, $at(90), 'Scanner 2 hatte kurz keinen Empfang (Funkloch hinter der Bühne). Der erste Scan hat gebucht, der zweite zeigte „bereits eingecheckt“. Keine Doppelbuchung, Ticket ist in Ordnung.');
        $this->reply($context, $request, $desk, $at(95), 'Hallo Anna, danke für den Hinweis und sorry für die Warterei! Scanner 2 hatte kurz keinen Empfang. Dein Check-in ist korrekt verbucht, es gibt keine Doppelbuchung. Viel Spaß weiter!');
        $this->transition($context, $request, SupportRequestState::Resolved, $desk, $at(100));

        // 2. A seat problem that is still being worked on, with an external
        // reference. The reporter names the seat the Floor slice gave them.
        $seatReporter = $this->member($context, 11);
        $seat = $seatReporter === null ? null : $this->seatAt($event, $seatReporter);
        $request = $this->open($context, [SupportCategory::Visibility, SupportCategory::Function], 'Mein Sitzplatz '.($seat ?? 'F-14').' wird im Saalplan als „frei“ angezeigt, obwohl ich dort seit gestern sitze. Ich habe die Seite zweimal neu geladen, es bleibt dabei. Kann ich einfach sitzen bleiben oder muss ich den Platz neu wählen?', $seatReporter, null, true, $slug, '/events/'.$slug, 'event.show', $at(180), clientError: "TypeError: Cannot read properties of undefined (reading 'seatId')\n    at SeatPlan.vue:212:31");
        $this->seen($context, $request, $desk, $at(200));
        $this->assign($context, $request, $desk, $at(202));
        $this->transition($context, $request, SupportRequestState::InProgress, $desk, $at(210));
        $this->note($context, $request, $desk, $at(215), 'Der Platz wurde über die Leitstelle verschoben, die Anzeige im Saalplan zieht nicht nach. Bitte den Projektions-Job für den Saalplan prüfen.');
        $this->reply($context, $request, $desk, $at(220), 'Danke für die Meldung! Du kannst ruhig an deinem Platz bleiben, wir kümmern uns darum, dass der Saalplan ihn wieder richtig anzeigt.');
        $this->externalReference($context, $request, '#1043 Saalplan-Projektion', $at(225));
        $this->reporterReply($context, $request, $seatReporter, $at(300), 'Danke, ich bleibe sitzen. Gerade steht der Platz wieder als belegt da, scheint behoben zu sein.');

        // 3. David cannot report his match result: seen, nobody on it yet.
        $request = $this->open($context, [SupportCategory::Function], 'Wir haben unser Match im CS2-Viertelfinale gewonnen, aber bei mir fehlt der Button „Ergebnis melden“. Als Team-Captain müsste ich das doch eintragen können?', $context->persona(Persona::David), null, true, $slug, '/my/tournaments', 'competition.my.tournaments', $ago(180));
        $this->seen($context, $request, $desk, $ago(150));

        // 4. A guest on the phone: opened, nobody on it yet. Seen rather than
        // left `received`: `KonventixSupportUnseen` (oldest unseen request
        // older than an hour) would otherwise fire on staging until somebody
        // opened it. Readers file their own request to see `received`.
        $request = $this->open($context, [SupportCategory::Display], 'Auf dem Handy überdeckt die Kopfleiste den Countdown auf der Startseite. Man kann die Zeit bis zum nächsten Turnier nicht lesen.', null, 'gast-handy@demo.konventix.invalid', true, $slug, '/', 'home', $ago(35), mobile: true);
        $this->seen($context, $request, $desk, $ago(20));

        // 5. A suggestion declined with an explanation.
        $request = $this->open($context, [SupportCategory::Suggestion], 'Könnte man an der Kaffeebar bargeldlos zahlen? Ich habe nie Münzen dabei und der Automat in der Halle nimmt nur Bargeld.', $this->member($context, 33), null, true, $slug, '/events/'.$slug, 'event.show', $at(240));
        $this->seen($context, $request, $desk, $at(300));
        $this->note($context, $request, $desk, $at(310), 'Kartenzahlung an der Bar scheitert am Mobilfunk in der Halle. Für diese LAN kein Thema, ggf. für die nächste mit eigenem Router prüfen.');
        $this->reply($context, $request, $desk, $at(320), 'Danke für die Idee! Leider haben wir in der Halle keinen stabilen Empfang für ein Kartenterminal, deshalb bleibt es an der Kaffeebar bei Bargeld. An der Kasse am Infopoint kannst du Guthaben aufladen. Wir nehmen den Vorschlag für die nächste LAN mit.');
        $this->transition($context, $request, SupportRequestState::WontFix, $desk, $at(330));

        // 6. The known issue: a slow seat plan, shown to everybody about to report it.
        $request = $this->open($context, [SupportCategory::Display, SupportCategory::Visibility], 'Der Saalplan lädt auf meinem alten Handy ewig (über 20 Sekunden) und bleibt dann grau. Am Laptop geht es ganz normal.', $this->member($context, 56), null, true, $slug, '/events/'.$slug, 'event.show', $ago(840), mobile: true, clientError: 'Script error. (slow script, aborted after 20000 ms)');
        $this->seen($context, $request, $desk, $ago(800));
        $this->assign($context, $request, $desk, $ago(790));
        $this->transition($context, $request, SupportRequestState::InProgress, $desk, $ago(780));
        $this->knownIssue($context, $request, $desk, $ago(770), 'Der Saalplan lädt auf älteren Smartphones langsam. Wir arbeiten an einer schlankeren Ansicht. Am Laptop oder Tablet läuft er normal.');
        $this->note($context, $request, $desk, $ago(765), 'Betrifft Geräte mit weniger als 2 GB Arbeitsspeicher, der Plan rendert alle 160 Plätze auf einmal. Schlankere Ansicht ist in Arbeit.');
        $this->externalReference($context, $request, '#1190', $ago(760));
    }

    /**
     * Purchase trouble around Demo-LAN Vorverkauf, over the last two weeks.
     */
    public function presale(ShowcaseContext $context, ShowcaseEvent $event): void
    {
        $desk = $this->staff->desk($context);

        if ($desk === null) {
            $context->note('operations: support requests for the presale event skipped, no support desk member.');

            return;
        }

        $slug = $event->event->slug;
        $now = $context->clock()->realNow();

        // 1. Emil's transfer is not booked: in progress, with the accounting reference.
        $request = $this->open($context, [SupportCategory::PurchaseAffected], 'Ich habe die Bestellung per Überweisung bezahlt (Betrag und Verwendungszweck stimmen), aber sie steht seit Tagen auf „offen“. Wann wird die Zahlung verbucht?', $context->persona(Persona::Emil), null, true, $slug, '/my/orders', 'commerce.mine.index', $now->subDays(4));
        $this->seen($context, $request, $desk, $now->subDays(4)->addHours(2));
        $this->assign($context, $request, $desk, $now->subDays(4)->addHours(2)->addMinutes(3));
        $this->transition($context, $request, SupportRequestState::InProgress, $desk, $now->subDays(4)->addHours(3));
        $this->note($context, $request, $desk, $now->subDays(4)->addHours(3)->addMinutes(10), 'Der Kontoauszug von Montag fehlt noch in der Buchhaltung. Sobald er da ist, die Zahlung manuell verbuchen und die Mahnstufe zurücknehmen.');
        $this->reply($context, $request, $desk, $now->subDays(3), 'Hallo Emil, wir haben deine Meldung gesehen. Die Bank hat uns den Kontoauszug noch nicht geliefert, deshalb ist die Zahlung noch nicht zugeordnet. Wir verbuchen sie von Hand, sobald er da ist, und melden uns dann bei dir.');
        $this->externalReference($context, $request, 'Buchhaltung: Kontoauszug KW 51', $now->subDays(3)->addMinutes(5));

        // 2. Ben's row ticket: answered and closed. He bought it five days
        // ago (Ticketing), so he asks in the days after.
        $request = $this->open($context, [SupportCategory::Function], 'Bei meinem 10er-Reihenticket kann ich nur fünf Plätze zuweisen, der Rest zeigt „Einladung offen“. Wo finde ich die Einladungslinks für die anderen?', $context->persona(Persona::Ben), null, true, $slug, '/my/tickets', 'admission.tickets.mine', $now->subDays(3));
        $this->seen($context, $request, $desk, $now->subDays(3)->addHours(1));
        $this->reply($context, $request, $desk, $now->subDays(3)->addHours(2), 'Hallo Ben, bei einem Reihenticket bekommt jede Person einen eigenen Einladungslink. Du findest ihn in der Ticketansicht hinter „Einladung offen“ (Link kopieren). Sobald die Person ihn annimmt, steht ihr Name auf dem Platz.');
        $this->transition($context, $request, SupportRequestState::Resolved, $desk, $now->subDays(2));

        // 3. A guest without an address: the cart was empty. Seen, no receipt possible.
        $request = $this->open($context, [SupportCategory::PurchaseAffected], 'Der Warenkorb war leer, obwohl ich vorhin zwei Tickets hineingelegt hatte. Beim Bezahlen kam nur „Keine Artikel“.', null, null, false, $slug, '/cart', 'commerce.cart.show', $now->subDays(2), mobile: true);
        $this->seen($context, $request, $desk, $now->subDays(2)->addHours(3));

        // 4. Paid twice: resolved, then reopened when the refund did not
        // arrive. The reporter is the buyer whose seat order the Ticketing
        // slice refunded ("Doppelt gekauft"), so the refund is in the console.
        $request = $this->open($context, [SupportCategory::PurchaseAffected], 'Ich habe für dieselbe Bestellung zweimal überwiesen (zweimal 35,00 €). Bitte erstattet mir die zweite Überweisung.', $this->refundedBuyer($event) ?? $this->member($context, 71), null, true, $slug, '/my/orders', 'commerce.mine.index', $now->subDays(5));
        $this->seen($context, $request, $desk, $now->subDays(5)->addHours(1));
        $this->reply($context, $request, $desk, $now->subDays(4), 'Hallo, danke für den Hinweis. Wir haben die zweite Überweisung gefunden und die Rückerstattung angestoßen. Sie sollte in den nächsten Tagen bei dir ankommen.');
        $this->transition($context, $request, SupportRequestState::Resolved, $desk, $now->subDays(4)->addHour());
        $this->transition($context, $request, SupportRequestState::InProgress, $desk, $now->subDays(3));
        $this->assign($context, $request, $desk, $now->subDays(3)->addMinutes(2));
        $this->note($context, $request, $desk, $now->subDays(3)->addMinutes(5), 'Wiedereröffnet: Die Rücküberweisung ist laut Kunde nicht angekommen. Bei der Bank nachfragen, ob sie ausgeführt wurde.');

        // 5. A guest with an address: a suggestion answered with a pointer.
        $request = $this->open($context, [SupportCategory::Suggestion], 'Gibt es einen Gruppenrabatt für Vereine oder Clans? Wir wären zu acht und würden gern zusammen sitzen.', null, 'verein-anfrage@demo.konventix.invalid', true, $slug, '/events/'.$slug, 'event.show', $now->subDays(7));
        $this->seen($context, $request, $desk, $now->subDays(7)->addHours(2));
        $this->reply($context, $request, $desk, $now->subDays(7)->addHours(3), 'Hallo, für Gruppen gibt es das Reihenticket „10er Reihe“: zehn Plätze nebeneinander, zehn Tickets auf einer Bestellung, zum günstigeren Preis. Du bekommst einen Einladungslink für jede Person.');
        $this->transition($context, $request, SupportRequestState::Resolved, $desk, $now->subDays(6));
    }

    /**
     * The request that ties Support to Identity's merge pair: one person, two
     * accounts, and the operator is asked to merge them. Only once: the
     * message is the marker.
     */
    public function general(ShowcaseContext $context): void
    {
        $desk = $this->staff->desk($context);
        $first = $this->member($context, OperationsIdentity::MERGE_FIRST);
        $second = $this->member($context, OperationsIdentity::MERGE_SECOND);

        if ($desk === null || $first === null || $second === null) {
            return;
        }

        $message = "Ich habe mich einmal mit E-Mail und einmal über einen Freund angemeldet und jetzt zwei Konten ({$first->name}, @{$first->username} und @{$second->username}). Tickets und Turnieranmeldungen liegen auf dem zweiten. Könnt ihr die beiden bitte zusammenführen?";

        if (SupportRequest::query()->where('filed_on_brand_id', $context->brand()->getKey())->where('message', $message)->exists()) {
            return;
        }

        $now = $context->clock()->realNow();
        $request = $this->open($context, [SupportCategory::Function], $message, $second, null, true, null, '/settings/profile', 'profile.edit', $now->subDays(3));
        $this->seen($context, $request, $desk, $now->subDays(3)->addHours(1));
        $this->assign($context, $request, $desk, $now->subDays(3)->addHours(1)->addMinutes(2));
        $this->transition($context, $request, SupportRequestState::InProgress, $desk, $now->subDays(3)->addHours(2));
        $this->note($context, $request, $desk, $now->subDays(3)->addHours(2)->addMinutes(10), 'Beide Konten gehören nachweislich derselben Person (gleicher Name, gleiche Rechnungsadresse). Im Benutzerbereich zusammenführen, vorher die Vorschau prüfen: Das zweite Konto bleibt bestehen.');
        $this->reply($context, $request, $desk, $now->subDays(2), 'Hallo, wir haben beide Konten gefunden und führen sie in den nächsten Tagen zusammen. Du kannst bis dahin mit dem zweiten Konto weiterspielen, nichts geht verloren.');
    }

    /**
     * @param  list<SupportCategory>  $categories
     */
    private function open(
        ShowcaseContext $context,
        array $categories,
        string $message,
        ?User $reporter,
        ?string $email,
        bool $consent,
        ?string $eventSlug,
        string $path,
        ?string $route,
        CarbonImmutable $at,
        bool $mobile = false,
        ?string $clientError = null,
    ): SupportRequest {
        $brand = $context->brand();
        $input = new SupportRequestInputData(
            categories: array_map(static fn (SupportCategory $category): string => $category->value, $categories),
            message: $message,
            email: $reporter === null ? $email : null,
            contactConsent: $consent,
            context: SupportClientContextData::ofNothing(),
        );
        $snapshot = $this->snapshot($context, $eventSlug, $reporter, $path, $route, $at, $mobile, $clientError);

        /** @var SupportRequest $request */
        $request = $context->clock()->at($at, fn (): mixed => $context->as('support')->dispatch(
            OpenSupportRequest::class,
            $input,
            $snapshot,
            $reporter === null ? null : (string) $reporter->getKey(),
            (string) $brand->getKey(),
        ));

        return $request;
    }

    /**
     * What the dialog would have captured, filled by hand: the factory
     * derives it from an HTTP request, and there is none here.
     */
    private function snapshot(
        ShowcaseContext $context,
        ?string $eventSlug,
        ?User $reporter,
        string $path,
        ?string $route,
        CarbonImmutable $at,
        bool $mobile,
        ?string $clientError,
    ): SupportContextData {
        $base = $this->baseUrl($context);
        $version = app(InstanceVersion::class);

        return new SupportContextData(
            pageCorrelationId: $this->correlationId(),
            submitCorrelationId: $this->correlationId(),
            url: $base.$path,
            route: $route,
            previousUrl: $base.'/events',
            previousCorrelationId: $this->correlationId(),
            recentVisits: [
                new SupportVisitData(url: $base.'/', correlationId: $this->correlationId(), at: $at->subMinutes(6)->toIso8601String()),
                new SupportVisitData(url: $base.'/events', correlationId: $this->correlationId(), at: $at->subMinutes(3)->toIso8601String()),
                new SupportVisitData(url: $base.$path, correlationId: $this->correlationId(), at: $at->subMinute()->toIso8601String()),
            ],
            release: $version->full(),
            commit: $version->commit(),
            brand: $context->brand()->slug,
            event: $eventSlug,
            userId: $reporter === null ? null : (string) $reporter->getKey(),
            locale: 'de',
            timezone: 'Europe/Berlin',
            userAgent: $mobile ? self::MOBILE : self::DESKTOP,
            viewport: $mobile ? new SupportViewportData(width: 390, height: 844, dpr: 3.0) : new SupportViewportData(width: 1440, height: 900, dpr: 1.0),
            clientSentAt: $at->toIso8601String(),
            receivedAt: $at->toIso8601String(),
            lastClientError: $clientError,
        );
    }

    private function seen(ShowcaseContext $context, SupportRequest $request, User $desk, CarbonImmutable $at): void
    {
        $this->act($context, $at, MarkSupportRequestSeen::class, $request, (string) $desk->getKey());
    }

    private function assign(ShowcaseContext $context, SupportRequest $request, User $desk, CarbonImmutable $at): void
    {
        if (! $this->staff->canBeAssigned($context)) {
            return;
        }

        $this->act($context, $at, AssignSupportRequest::class, $request, (string) $desk->getKey());
    }

    private function transition(ShowcaseContext $context, SupportRequest $request, SupportRequestState $to, User $desk, CarbonImmutable $at): void
    {
        $this->act($context, $at, TransitionSupportRequest::class, $request, $to, (string) $desk->getKey());
    }

    private function note(ShowcaseContext $context, SupportRequest $request, User $desk, CarbonImmutable $at, string $body): void
    {
        $this->act($context, $at, PostSupportMessage::class, $request, MessageVisibility::Internal, $body, (string) $desk->getKey());
    }

    private function reply(ShowcaseContext $context, SupportRequest $request, User $desk, CarbonImmutable $at, string $body): void
    {
        $this->act($context, $at, PostSupportMessage::class, $request, MessageVisibility::External, $body, (string) $desk->getKey());
    }

    private function reporterReply(ShowcaseContext $context, SupportRequest $request, ?User $reporter, CarbonImmutable $at, string $body): void
    {
        if ($reporter === null) {
            return;
        }

        $this->act($context, $at, PostReporterReply::class, $request, $body, (string) $reporter->getKey());
    }

    private function knownIssue(ShowcaseContext $context, SupportRequest $request, User $desk, CarbonImmutable $at, string $notice): void
    {
        $this->act($context, $at, MarkKnownIssue::class, $request, true, $notice, (string) $desk->getKey());
    }

    private function externalReference(ShowcaseContext $context, SupportRequest $request, string $reference, CarbonImmutable $at): void
    {
        $this->act($context, $at, SetExternalReference::class, $request, $reference);
    }

    /**
     * One Action at one moment of the request's history, on a fresh row: the
     * Actions write through query builders too, and a stale model would
     * believe the old state.
     *
     * @param  class-string  $action
     */
    private function act(ShowcaseContext $context, CarbonImmutable $at, string $action, SupportRequest $request, mixed ...$arguments): void
    {
        $request->refresh();

        $context->clock()->at($at, fn (): mixed => $context->as('support')->dispatch($action, $request, ...$arguments));
    }

    /**
     * The place `$person` sits on at the event, as the Floor slice seated
     * them (a booking bound to a ticket they hold), or null.
     */
    private function seatAt(ShowcaseEvent $event, User $person): ?string
    {
        $tickets = Admission::query()
            ->where('event_id', $event->event->getKey())
            ->where('holder_user_id', $person->getKey())
            ->pluck('id');
        $placeId = ResourceBooking::query()
            ->whereIn('admission_id', $tickets)
            ->whereIn('state', BookingState::occupyingValues())
            ->value('resource_id');

        return $placeId === null ? null : Resource::query()->whereKey($placeId)->value('ref');
    }

    /** The buyer of the event's refunded order (the Ticketing slice's "Doppelt gekauft"), or null. */
    private function refundedBuyer(ShowcaseEvent $event): ?User
    {
        $payer = Order::query()
            ->where('event_id', $event->event->getKey())
            ->where('status', OrderStatus::Refunded)
            ->orderBy('created_at')
            ->value('payer_user_id');

        return is_string($payer) ? User::query()->whereKey($payer)->first() : null;
    }

    private function member(ShowcaseContext $context, int $number): ?User
    {
        /** @var User|null */
        return $context->members()->get($number - 1);
    }

    private function correlationId(): string
    {
        return Str::lower((string) Str::ulid());
    }

    private function baseUrl(ShowcaseContext $context): string
    {
        $host = $context->brand()->domains()->where('is_primary', true)->value('host');
        $scheme = parse_url((string) config('app.url'), PHP_URL_SCHEME);

        return (is_string($scheme) && $scheme !== '' ? $scheme : 'http').'://'.(is_string($host) && $host !== '' ? $host : 'demo.localhost');
    }
}
