<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Operations;

use Carbon\CarbonImmutable;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Illuminate\Support\Str;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Actions\AddSuppression;
use Konventix\Messaging\Actions\ArchiveNotification;
use Konventix\Messaging\Actions\LiftSuppression;
use Konventix\Messaging\Actions\MarkNotificationRead;
use Konventix\Messaging\Actions\RecordBounce;
use Konventix\Messaging\Actions\SaveTemplateOverride;
use Konventix\Messaging\Actions\UpdateBrandMailSettings;
use Konventix\Messaging\Actions\UpdateNotificationPreferences;
use Konventix\Messaging\Bounces\BounceKind;
use Konventix\Messaging\Bounces\BounceProcessor;
use Konventix\Messaging\Bounces\Classification;
use Konventix\Messaging\Data\MailSettingsData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Models\InboxNotification;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\NotificationPreference;
use Konventix\Messaging\Models\Suppression;
use Konventix\Messaging\Models\TemplateOverride;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Platform\Authorization\Actor;

/**
 * Messaging on the demo brand (STORY.md "Brand-wide"): the sender identity on
 * the application mailer, three German template overrides, the suppression
 * list, a delivery log with every status, and inbox notices for the personas.
 *
 * What goes through an Action: the mail settings, the overrides, the
 * suppressions (and the lift), the preference, read and archive of a notice,
 * and the two bounces (`RecordBounce`, which suppresses the address and, for
 * a hard bounce, marks the account's address undeliverable through Identity's
 * own listener). What is written as a row: the delivery-log rows and the
 * inbox notices. No Action writes those: the log row is the `SendMessage`
 * service's bookkeeping and the transport's outcome (sent, failed, withheld),
 * and a real send would dial the application's mailer (Mailpit on staging)
 * and, for every showcase address, land on `skipped` because the reserved
 * `.invalid` domain can never receive mail.
 *
 * Operator-wide settings (the operator mail transport, the bounce mailbox)
 * are never touched (D-DEMO-06): the brand keeps no transport of its own and
 * therefore no bounce mailbox either.
 */
final class OperationsMessaging
{
    /** Marks the delivery-log block as seeded; a re-run finds it and skips. */
    public const string LOG_MARKER = 'showcase:delivery-log';

    /** Marks the persona notices as seeded, for the same reason. */
    public const string INBOX_MARKER = 'showcase:inbox';

    /** The member whose address bounced for good (hard bounce, undeliverable mark): member 098. */
    public const int HARD_BOUNCE_MEMBER = 98;

    /** Addresses on the suppression list that belong to no account. */
    public const string SUPPRESSED_HARD = 'ehemaliger-teilnehmer@demo.konventix.invalid';

    public const string SUPPRESSED_SOFT = 'postfach-voll@demo.konventix.invalid';

    public const string SUPPRESSED_COMPLAINT = 'spam-beschwerde@demo.konventix.invalid';

    public const string SUPPRESSED_LIFTED = 'adresse-repariert@demo.konventix.invalid';

    public function __construct(private readonly TemplateRegistry $templates) {}

    /**
     * Brand-wide configuration, before the first phase: the brand's mail
     * goes out as the brand, through the application's own mailer.
     */
    public function setUp(ShowcaseContext $context): void
    {
        $this->settings($context);
        $this->overrides($context);
        $this->suppressions($context);
        $this->preferences($context);
    }

    /**
     * After every phase: the history that refers to the events, and the
     * notices that sit in the personas' bells.
     */
    public function finish(ShowcaseContext $context): void
    {
        $this->deliveryLog($context);
        $this->inbox($context);
    }

    private function settings(ShowcaseContext $context): void
    {
        $brand = $context->brand();

        if (BrandMailSettings::withoutBrandScope()->where('brand_id', $brand->getKey())->exists()) {
            return;
        }

        $host = $this->host($context);

        // No transport: the brand sends through the application mailer
        // (ADR-0028's fallback) and keeps no bounce mailbox of its own.
        $context->as('messaging')->dispatch(UpdateBrandMailSettings::class, (string) $brand->getKey(), new MailSettingsData(
            fromName: $brand->name,
            fromAddress: "noreply@{$host}",
            replyTo: "hallo@{$host}",
            timezone: 'Europe/Berlin',
        ));
    }

    private function overrides(ShowcaseContext $context): void
    {
        foreach ($this->overrideDefinitions() as $override) {
            $exists = TemplateOverride::query()
                ->where('template_key', $override['key'])
                ->where('locale', 'de')
                ->exists();

            if ($exists || ! $this->templates->has($override['key'])) {
                continue;
            }

            $context->as('messaging')->dispatch(
                SaveTemplateOverride::class,
                $context->brand(),
                $override['key'],
                'de',
                $override['subject'],
                $override['body'],
            );
        }
    }

    /**
     * Three rewrites in the house voice: the registration confirmation, the
     * receipt of a support report and the announcement mail. Each uses only
     * what the override guard allows (echoes of payload fields, `@if`,
     * `@isset`, `@foreach`).
     *
     * @return list<array{key: string, subject: string, body: string}>
     */
    private function overrideDefinitions(): array
    {
        return [
            [
                'key' => 'registration.confirmed',
                'subject' => 'Du bist dabei: {{ $registrationTypeName }}',
                'body' => <<<'BLADE'
                    @if ($holderName)
                    <p>Hi {{ $holderName }},</p>
                    @else
                    <p>Hi,</p>
                    @endif
                    @if ($eventName)
                    <p>schön, dass du dabei bist: Deine Anmeldung als <strong>{{ $registrationTypeName }}</strong> für {{ $eventName }} ist bestätigt.</p>
                    @else
                    <p>schön, dass du dabei bist: Deine Anmeldung als <strong>{{ $registrationTypeName }}</strong> ist bestätigt.</p>
                    @endif
                    @isset($cartUrl)
                    <p>Zum Bezahlen geht es über deinen <a href="{{ $cartUrl }}">Warenkorb</a>. Dein Platz ist dort bis {{ $cartHoldExpiresAt }} für dich reserviert.</p>
                    @endisset
                    <p>Alles Weitere – Einlass, Sitzplatz, Unterlagen – findest du auf deiner <a href="{{ $registrationUrl }}">Anmeldeseite</a>.</p>
                    <p>Bis bald in der Demo-Halle!<br>Dein Konventix-Demo-Team</p>
                    BLADE,
            ],
            [
                'key' => 'support.request-received',
                'subject' => 'Danke für deine Meldung {{ $reference }}',
                'body' => <<<'BLADE'
                    <p>Hi,</p>
                    <p>danke, dass du uns Bescheid gibst – das hilft uns bei der nächsten LAN. Deine Meldung hat die Nummer <strong>{{ $reference }}</strong> ({{ $categories }}).</p>
                    <p>{{ $accessNoteDe }}</p>
                    <p><a href="{{ $requestUrl }}">Meldung ansehen</a></p>
                    <p>Dein Demo-Support</p>
                    BLADE,
            ],
            [
                'key' => 'messaging.announcement',
                'subject' => '{{ $title }} – Neuigkeiten von Konventix Demo',
                'body' => <<<'BLADE'
                    <p>Es gibt Neuigkeiten von <strong>Konventix Demo</strong>:</p>
                    <p><strong>{{ $title }}</strong></p>
                    @isset ($paragraphs)
                    @foreach ($paragraphs as $paragraph)
                    <p>
                    @foreach ($paragraph as $line)
                    {{ $line }}<br>
                    @endforeach
                    </p>
                    @endforeach
                    @endisset
                    @if ($url)
                    <p><a href="{{ $url }}">Zum Beitrag</a></p>
                    @endif
                    BLADE,
            ],
        ];
    }

    /**
     * A hard bounce, a repeated soft bounce and a spam complaint that still
     * block, and an entry an operator has already lifted (the screen's one
     * button needs something it has been pressed on). None of the addresses
     * belongs to an account, so Identity marks nobody; the account whose
     * address bounced is {@see self::bounces()}'s.
     */
    private function suppressions(ShowcaseContext $context): void
    {
        $brandId = (string) $context->brand()->getKey();
        $definitions = [
            [self::SUPPRESSED_HARD, 'hard_bounce', 40, false],
            [self::SUPPRESSED_SOFT, 'soft_bounce_repeated', 21, false],
            [self::SUPPRESSED_COMPLAINT, 'complaint', 9, false],
            [self::SUPPRESSED_LIFTED, 'hard_bounce', 30, true],
        ];

        foreach ($definitions as [$email, $reason, $daysAgo, $lifted]) {
            if (Suppression::query()->where('channel', Channel::Mail)->where('email', $email)->exists()) {
                continue;
            }

            $addedAt = $context->clock()->realNow()->subDays($daysAgo);

            /** @var Suppression $suppression */
            $suppression = $context->clock()->at($addedAt, fn (): Suppression => $context->as('messaging')
                ->dispatch(AddSuppression::class, $brandId, Channel::Mail, $email, null, $reason));

            if ($lifted) {
                $context->clock()->at(
                    $addedAt->addDays(3),
                    fn () => $context->as('messaging')->dispatch(LiftSuppression::class, $suppression),
                );
            }
        }
    }

    /**
     * David muted announcement mail and kept the bell: the per-channel
     * granularity is the point of the preference table (ADR-0041), and the
     * log row that records the refusal ({@see self::deliveryLog()}) needs
     * the preference to be true.
     */
    private function preferences(ShowcaseContext $context): void
    {
        $david = $context->persona(Persona::David);

        $exists = NotificationPreference::query()
            ->where('recipient_id', $david->getKey())
            ->where('topic_key', 'content.announcements')
            ->where('channel', Channel::Mail)
            ->exists();

        if ($exists) {
            return;
        }

        $context->dispatcher()->as(Actor::fromPrincipal($david))->dispatch(
            UpdateNotificationPreferences::class,
            (string) $david->getKey(),
            [['topic' => 'content.announcements', 'channel' => Channel::Mail->value, 'enabled' => false]],
        );
    }

    /**
     * Every status the log screen distinguishes, tied to the events and
     * their people. `sent` and `failed` are the transport's verdicts and
     * `withheld` the off-production guard's; the refusals (`suppressed`,
     * `skipped`) are what `SendMessage` writes; the two bounces are real
     * ones, recorded the way the bounce mailbox collector does.
     */
    private function deliveryLog(ShowcaseContext $context): void
    {
        if (MessageRecord::query()->where('correlation_key', self::LOG_MARKER)->exists()) {
            return;
        }

        $now = $context->clock()->realNow();
        $anna = $context->persona(Persona::Anna);
        $ben = $context->persona(Persona::Ben);
        $david = $context->persona(Persona::David);
        $emil = $context->persona(Persona::Emil);
        $frieda = $context->persona(Persona::Frieda);
        $hanna = $context->persona(Persona::Hanna);
        $members = $context->members();

        $presale = $context->event(ShowcaseStage::Presale);
        $live = $context->event(ShowcaseStage::Live);
        $concluded = $context->event(ShowcaseStage::Concluded);
        $presaleName = $this->eventName($presale, 'Demo-LAN Vorverkauf');
        $liveName = $this->eventName($live, 'Demo-LAN Live');
        $concludedName = $this->eventName($concluded, 'Demo-LAN Rückblick');
        $base = $this->baseUrl($context);

        // Vorverkauf: confirmations, the transfer instructions, a dunning notice.
        $this->row($context, 'registration.confirmed', $anna, MessageStatus::Sent, $now->subDays(6), [
            'holderName' => $anna->name,
            'eventName' => $presaleName,
            'registrationTypeName' => 'Sitzplatz',
            'registrationUrl' => "{$base}/my/registrations",
        ]);
        $this->row($context, 'registration.confirmed', $ben, MessageStatus::Sent, $now->subDays(6)->addHours(2), [
            'holderName' => $ben->name,
            'eventName' => $presaleName,
            'registrationTypeName' => '10er Reihe',
            'registrationUrl' => "{$base}/my/registrations",
        ]);
        $this->row($context, 'commerce.order-confirmation-bank-transfer', $emil, MessageStatus::Sent, $now->subDays(5), [
            'recipientName' => $emil->name,
            'accountHolder' => 'Konventix Demo e. V.',
            'iban' => 'DE02120300000000202051',
            'bic' => 'BYLADEM1001',
            'bankName' => 'Demo-Bank Stralsund',
            'currency' => 'EUR',
        ], topic: null);
        $this->row($context, 'messaging.dunning-notice', $emil, MessageStatus::Sent, $now->subDays(2), [], topic: 'commerce.dunning');
        $this->row($context, 'support.request-received', $frieda, MessageStatus::Queued, $now->subMinutes(2), [
            'requestUrl' => "{$base}/my/support-requests",
        ]);

        // Live: an announcement that went out, one held for the digest window
        // (quiet hours: it leaves at 08:00), one held by the mail quota (the
        // next day's window). Both holds are due within a day: the sweep
        // releases them then, and the log screen shows them until it does.
        $announcement = [
            'title' => "Einlass bei {$liveName}: Heute Sitzplätze mit Steckdose zuerst",
            'url' => "{$base}/news",
            'paragraphs' => [['Die Türen sind bis 22 Uhr offen.', 'Sitzplatz-Tickets zeigst du am Einlass als QR-Code vor.']],
        ];
        $this->row($context, 'messaging.announcement', $anna, MessageStatus::Sent, $now->subHours(20), $announcement, topic: 'content.announcements', urgent: true);
        $this->row($context, 'messaging.announcement', $ben, MessageStatus::Held, $now->subMinutes(12), $announcement, topic: 'content.announcements', extra: [
            'hold_until' => $this->nextMorning($now),
        ]);
        $this->row($context, 'messaging.announcement', $members[10], MessageStatus::Held, $now->subMinutes(9), $announcement, topic: 'content.announcements', bulk: true, extra: [
            // The day's quota is spent: the next free window is tomorrow's.
            'hold_until' => $now->setTimezone('UTC')->addDay()->startOfDay()->setTimezone($this->appTimezone()),
            'hold_reason' => 'mail_quota',
        ]);

        // The transport's other verdicts.
        $this->row($context, 'messaging.announcement', $members[20], MessageStatus::Failed, $now->subHours(7), $announcement, topic: 'content.announcements', extra: [
            'attempts' => 3,
            'last_error' => 'Connection could not be established with host "smtp.demo-relay.example:587": Operation timed out',
            'failed_at' => $now->subHours(7)->addMinutes(6),
        ]);
        $this->row($context, 'registration.confirmed', $members[21], MessageStatus::Withheld, $now->subDays(1), [
            'holderName' => $members[21]->name,
            'eventName' => $liveName,
            'registrationTypeName' => 'Sitzplatz',
            'registrationUrl' => "{$base}/my/registrations",
        ], extra: [
            'status_reason' => 'mail_allowlist',
            'attempts' => 1,
        ]);

        // Refused before dispatch: the list, a preference, a placeholder address.
        $this->row($context, 'messaging.announcement', null, MessageStatus::Suppressed, $now->subDays(3), $announcement, topic: 'content.announcements', email: self::SUPPRESSED_HARD, extra: [
            'status_reason' => 'suppression_list',
        ]);
        $this->row($context, 'messaging.announcement', $david, MessageStatus::Suppressed, $now->subHours(20), $announcement, topic: 'content.announcements', urgent: true, extra: [
            'status_reason' => 'preferences',
        ]);
        $this->row($context, 'registration.confirmed', null, MessageStatus::Skipped, $now->subDays(4), [
            'holderName' => 'Gast',
            'eventName' => $presaleName,
            'registrationTypeName' => 'Besuch',
            'registrationUrl' => "{$base}/my/registrations",
        ], email: 'gast-ohne-adresse@pending.invalid', extra: [
            'status_reason' => 'undeliverable_address',
        ]);

        // The Rückblick's after-show mail, four months ago.
        $this->row($context, 'messaging.announcement', $ben, MessageStatus::Sent, $concluded === null ? $now->subMonths(4) : CarbonImmutable::instance($concluded->endsAtInstant())->setTimezone($this->appTimezone())->addDays(2), [
            'title' => "Danke für {$concludedName}: Fotos und Ergebnisse sind online",
            'url' => "{$base}/news",
            'paragraphs' => [['Die Galerie ist freigeschaltet und die Turnierergebnisse stehen fest.']],
        ], topic: 'content.announcements');

        $this->bounces($context, $now, $hanna);
    }

    /**
     * Two delivered mails that bounced afterwards, recorded exactly as the
     * collector records a bounce from the bounce mailbox. The hard bounce
     * suppresses the address and makes Identity mark the member's address
     * undeliverable (#529); the soft one is the first of three that would.
     */
    private function bounces(ShowcaseContext $context, CarbonImmutable $now, User $hanna): void
    {
        /** @var User|null $member */
        $member = $context->members()->get(self::HARD_BOUNCE_MEMBER - 1);

        if ($member === null) {
            return;
        }

        $base = $this->baseUrl($context);
        // Which configuration collected the bounce (`operator`, `brand`, `manual`):
        // the brand keeps no mailbox of its own, so the operator's did.
        $mailbox = 'operator';
        $presale = $context->event(ShowcaseStage::Presale);

        $hard = $this->row($context, 'registration.confirmed', $member, MessageStatus::Sent, $now->subDays(3), [
            'holderName' => $member->name,
            'eventName' => $this->eventName($presale, 'Demo-LAN Vorverkauf'),
            'registrationTypeName' => 'Sitzplatz',
            'registrationUrl' => "{$base}/my/registrations",
        ]);
        $soft = $this->row($context, 'messaging.announcement', $hanna, MessageStatus::Sent, $now->subDays(1), [
            'title' => 'Hinweis für die Einlass-Crew: Schichtübergabe um 14 Uhr',
            'url' => "{$base}/news",
        ], topic: 'content.announcements');

        $bounces = [
            [$hard, new Classification(
                kind: BounceKind::Hard,
                source: 'dsn',
                statusCode: '5.1.1',
                diagnostic: "550 5.1.1 <{$member->email}>: Recipient address rejected: User unknown in virtual mailbox table",
                finalRecipient: $member->email,
            ), BounceProcessor::bounceKey('showcase-hard-'.$hard->getKey(), ''), $now->subDays(3)->addMinutes(4)],
            [$soft, new Classification(
                kind: BounceKind::Soft,
                source: 'dsn',
                statusCode: '4.2.2',
                diagnostic: "452 4.2.2 <{$hanna->email}>: Mailbox full, try again later",
                finalRecipient: $hanna->email,
            ), BounceProcessor::bounceKey('showcase-soft-'.$soft->getKey(), ''), $now->subDays(1)->addMinutes(11)],
        ];

        foreach ($bounces as [$record, $classification, $key, $receivedAt]) {
            $context->clock()->at($receivedAt, fn () => $context->as('messaging')->dispatch(
                RecordBounce::class,
                $record,
                $classification,
                $key,
                $mailbox,
                $receivedAt,
            ));
        }
    }

    /**
     * One notice per row in the personas' bells: unread, read (through
     * `MarkNotificationRead`, as the person) and archived (through
     * `ArchiveNotification`). The in-app channel's delivery is the inbox row,
     * so each notice comes with the `sent` log row of its in-app envelope.
     */
    private function inbox(ShowcaseContext $context): void
    {
        if (MessageRecord::query()->where('correlation_key', self::INBOX_MARKER)->exists()) {
            return;
        }

        $now = $context->clock()->realNow();
        $base = $this->baseUrl($context);
        $live = $context->event(ShowcaseStage::Live);
        $presale = $context->event(ShowcaseStage::Presale);
        $liveName = $this->eventName($live, 'Demo-LAN Live');
        $presaleName = $this->eventName($presale, 'Demo-LAN Vorverkauf');

        $liveUrl = $live === null ? '/events' : '/events/'.$live->slug;

        // [persona, title, body, path or null, topic, when, state]
        $notices = [
            [Persona::Anna, 'Willkommen bei Konventix Demo', 'Schön, dass du da bist. Unter „Meine Anmeldungen“ findest du alle deine Tickets.', '/my/registrations', 'content.announcements', $now->subDays(30), 'read'],
            [Persona::Anna, "Dein Platz bei {$liveName}", 'Dein Sitzplatz ist gewählt. Du findest ihn im Saalplan der Veranstaltung.', $liveUrl, 'content.announcements', $now->subHours(26), 'unread'],
            [Persona::Anna, 'Deine Meldung wurde bearbeitet', 'Der Check-in am Einlass ist geklärt: Dein Ticket ist korrekt verbucht.', '/my/support-requests', 'support.request-updates', $now->subHours(22), 'unread'],
            [Persona::Anna, 'Der Saalplan wurde aktualisiert', 'Die Reihen A bis D stehen jetzt bei den Steckdosen. Deine Sitzplatz-Wahl bleibt unverändert.', $liveUrl, 'content.announcements', $now->subDays(9), 'archived'],
            [Persona::Ben, "Vorverkauf gestartet: {$presaleName}", 'Deine 10er Reihe wartet noch auf Mitspielende. Lade sie mit dem Link in deinem Reihenticket ein.', '/my/tickets', 'content.announcements', $now->subDays(6), 'unread'],
            [Persona::Ben, 'Neu im Programm: Rocket League 2on2', 'Die Anmeldung für das Turnier ist offen. Teams findest du unter „Meine Turniere“.', '/my/tournaments', 'content.announcements', $now->subDays(12), 'read'],
            [Persona::Clara, 'Schichtplan geändert', 'Deine Schicht am Infopoint beginnt eine Stunde früher. Bitte prüfe deinen Dienstplan.', null, 'content.announcements', $now->subHours(5), 'unread'],
            [Persona::David, 'Dein nächstes Match', 'Dein CS2-Match im Viertelfinale startet bald. Bitte melde dich an der Turnierleitung.', '/my/tournaments', 'content.announcements', $now->subHours(2), 'unread'],
            [Persona::David, 'Anmeldung bestätigt', 'Dein Team ist für den CS2 5on5 Cup beim Vorverkauf-Event vorgemerkt.', '/my/tournaments', 'content.announcements', $now->subDays(5), 'read'],
            [Persona::Emil, 'Offene Bestellung', 'Wir haben deine Überweisung noch nicht gefunden. Bitte prüfe Betrag und Verwendungszweck.', '/my/orders', null, $now->subDays(2), 'unread'],
            [Persona::Frieda, 'Willkommen bei Konventix Demo', 'Dein Konto ist startklar. Probiere einen Kauf mit einer Stripe-Testkarte aus.', '/events', 'content.announcements', $now->subDays(2), 'read'],
            [Persona::Hanna, 'Einlass: Scanner 2 ist zurück', 'Der zweite Scanner ist wieder im Netz. Ihr könnt beide Spuren öffnen.', null, 'content.announcements', $now->subHours(18), 'read'],
        ];

        foreach ($notices as [$persona, $title, $body, $path, $topic, $at, $state]) {
            $this->notice($context, $context->persona($persona), $title, $body, $path === null ? null : $base.$path, $topic, $at, $state);
        }
    }

    private function notice(
        ShowcaseContext $context,
        User $recipient,
        string $title,
        string $body,
        ?string $url,
        ?string $topic,
        CarbonImmutable $at,
        string $state,
    ): void {
        $messageId = (string) Str::ulid();
        $at = $at->setTimezone($this->appTimezone());

        $context->clock()->at($at, function () use ($context, $recipient, $title, $body, $url, $topic, $at, $messageId): void {
            $record = new MessageRecord([
                'id' => $messageId,
                'recipient_id' => (string) $recipient->getKey(),
                'recipient_email' => $recipient->email,
                'recipient_locale' => 'de',
                'channel' => Channel::InApp,
                'template_key' => 'messaging.announcement',
                'topic_key' => $topic,
                'status' => MessageStatus::Sent,
                'payload' => ['title' => $title, 'url' => $url],
                'attempts' => 1,
                'urgent' => false,
                'bulk' => false,
                'correlation_key' => self::INBOX_MARKER,
                'queued_at' => $at,
                'sent_at' => $at->addSeconds(2),
            ]);
            $record->forceFill(['brand_id' => $context->brand()->getKey()])->save();

            $notification = new InboxNotification([
                'recipient_id' => (string) $recipient->getKey(),
                'message_id' => $messageId,
                'topic_key' => $topic,
                'title' => $title,
                'body' => '<p>'.e($body).'</p>',
                'url' => $url,
            ]);
            $notification->forceFill(['brand_id' => $context->brand()->getKey()])->save();
        });

        if ($state === 'unread') {
            return;
        }

        /** @var InboxNotification $notification */
        $notification = InboxNotification::query()->where('message_id', $messageId)->sole();
        $asRecipient = $context->dispatcher()->as(Actor::fromPrincipal($recipient));

        $context->clock()->at($at->addHours(2), fn () => $asRecipient->dispatch(MarkNotificationRead::class, $notification));

        if ($state === 'archived') {
            $context->clock()->at($at->addDay(), fn () => $asRecipient->dispatch(ArchiveNotification::class, $notification->refresh()));
        }
    }

    /**
     * One delivery-log row at `$at`, in the shape `SendMessage` and the
     * sending job leave: the typed payload is the template's own sample with
     * this row's fields on top, so the console's resend rebuilds it.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $extra  columns written as they are
     */
    private function row(
        ShowcaseContext $context,
        string $templateKey,
        ?User $recipient,
        MessageStatus $status,
        CarbonImmutable $at,
        array $payload,
        ?string $topic = null,
        bool $urgent = false,
        bool $bulk = false,
        ?string $email = null,
        array $extra = [],
    ): MessageRecord {
        $at = $at->setTimezone($this->appTimezone());
        $sample = $this->templates->has($templateKey) ? $this->templates->get($templateKey)->sample : [];
        $attempts = in_array($status, [MessageStatus::Sent, MessageStatus::Withheld], true) ? 1 : 0;

        $attributes = [
            'id' => (string) Str::ulid(),
            'recipient_id' => $recipient === null ? null : (string) $recipient->getKey(),
            'recipient_email' => $email ?? ($recipient === null ? 'unbekannt@demo.konventix.invalid' : $recipient->email),
            'recipient_locale' => 'de',
            'channel' => Channel::Mail,
            'template_key' => $templateKey,
            'topic_key' => $topic,
            'status' => $status,
            'payload' => array_replace($sample, $payload),
            'attempts' => $attempts,
            'urgent' => $urgent,
            'bulk' => $bulk,
            'correlation_key' => self::LOG_MARKER,
            'queued_at' => $at,
            'sent_at' => $status === MessageStatus::Sent ? $at->addSeconds(3) : null,
        ];

        return $context->clock()->at($at, function () use ($context, $attributes, $extra): MessageRecord {
            $record = new MessageRecord([...$attributes, ...$extra]);
            $record->forceFill(['brand_id' => $context->brand()->getKey()])->save();

            return $record;
        });
    }

    /**
     * The event's name as the log prints it, or the stage's own name when the
     * event is not there (a run without it, never a complete showcase).
     */
    private function eventName(?Event $event, string $fallback): string
    {
        return $event === null ? $fallback : $event->name;
    }

    /**
     * Instants are handed to the models in the application's zone: an
     * attribute carrying another zone is stored as its wall time and lands
     * hours off.
     */
    private function appTimezone(): string
    {
        return (string) config('app.timezone', 'UTC');
    }

    private function nextMorning(CarbonImmutable $now): CarbonImmutable
    {
        $local = $now->setTimezone('Europe/Berlin');
        $morning = $local->setTime(8, 0);

        return ($local->greaterThanOrEqualTo($morning) ? $morning->addDay() : $morning)->setTimezone($this->appTimezone());
    }

    private function host(ShowcaseContext $context): string
    {
        $host = $context->brand()->domains()->where('is_primary', true)->value('host');

        return is_string($host) && $host !== '' ? $host : 'demo.localhost';
    }

    private function baseUrl(ShowcaseContext $context): string
    {
        $scheme = parse_url((string) config('app.url'), PHP_URL_SCHEME);

        return (is_string($scheme) && $scheme !== '' ? $scheme : 'http').'://'.$this->host($context);
    }
}
