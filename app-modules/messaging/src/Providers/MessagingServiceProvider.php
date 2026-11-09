<?php

declare(strict_types=1);

namespace Konventix\Messaging\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Konventix\Commerce\Events\DunningLevelRaised;
use Konventix\Compliance\Enums\RetentionClockStart;
use Konventix\Compliance\Events\RetentionPeriodElapsed;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Retention\RetentionCategoryRegistry;
use Konventix\Content\Events\AnnouncementPublished;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Messaging\Bounces\BounceMailboxes;
use Konventix\Messaging\Bounces\Imap\WebklexBounceInboxFactory;
use Konventix\Messaging\Bounces\OperatorBounceMailboxSettings;
use Konventix\Messaging\Branding\BrandMailIdentityResolver;
use Konventix\Messaging\Channels\ChannelMap;
use Konventix\Messaging\Channels\InAppChannel;
use Konventix\Messaging\Channels\MailChannel;
use Konventix\Messaging\Channels\PushChannel;
use Konventix\Messaging\Channels\WebPushSender;
use Konventix\Messaging\Console\AdvanceNoticesCommand;
use Konventix\Messaging\Console\CollectBouncesCommand;
use Konventix\Messaging\Console\CompareTemplateEnginesCommand;
use Konventix\Messaging\Console\FlushHeldMessagesCommand;
use Konventix\Messaging\Console\GenerateVapidKeysCommand;
use Konventix\Messaging\Console\IngestBounceCommand;
use Konventix\Messaging\Console\SendNoticeSummariesCommand;
use Konventix\Messaging\Contracts\BounceInboxFactory;
use Konventix\Messaging\Contracts\MessageChannel;
use Konventix\Messaging\Contracts\OnCallRoster;
use Konventix\Messaging\Contracts\PushSender;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Events\MessageBounced;
use Konventix\Messaging\Events\MessageDelivered;
use Konventix\Messaging\Events\MessageFailed;
use Konventix\Messaging\Events\MessageSuppressed;
use Konventix\Messaging\Gdpr\MessagingGdprHandler;
use Konventix\Messaging\Imports\MessagingImportSummary;
use Konventix\Messaging\Listeners\Metrics\RecordBounceMetrics;
use Konventix\Messaging\Listeners\Metrics\RecordMessageMetrics;
use Konventix\Messaging\Listeners\MoveMessagingDataOnAccountsMerged;
use Konventix\Messaging\Listeners\NotifyAuthorOfReply;
use Konventix\Messaging\Listeners\ProjectRecipient;
use Konventix\Messaging\Listeners\PruneDeliveryLog;
use Konventix\Messaging\Listeners\SendAnnouncementNotifications;
use Konventix\Messaging\Listeners\SendDunningNotice;
use Konventix\Messaging\Metrics\MessagingGauges;
use Konventix\Messaging\Metrics\MessagingMetrics;
use Konventix\Messaging\Notices\NoticeTypeRegistry;
use Konventix\Messaging\Notices\StoredOnCallRoster;
use Konventix\Messaging\Queries\MailSettingsQuery;
use Konventix\Messaging\Queries\MailsSentQuery;
use Konventix\Messaging\Queries\MessageLogQuery;
use Konventix\Messaging\Queries\NoticeChainSettingsQuery;
use Konventix\Messaging\Queries\OnCallRosterQuery;
use Konventix\Messaging\Queries\SuppressionsQuery;
use Konventix\Messaging\Queries\TemplateOverridesQuery;
use Konventix\Messaging\Sending\ResolveBrandTimezone;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Messaging\Topics\Topic;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Brands\BrandTimezones;
use Konventix\Platform\Dashboard\DashboardCard;
use Konventix\Platform\Dashboard\DashboardCards;
use Konventix\Platform\Events\CommentModerated;
use Konventix\Platform\Events\CommentPosted;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Observability\MetricCatalog;
use RuntimeException;
use Spatie\Prometheus\Facades\Prometheus;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class MessagingServiceProvider extends ModuleServiceProvider
{
    /**
     * Kernel module: always active for every brand, never gated.
     */
    protected bool $gateable = false;

    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'messaging';
    }

    public function boot(): void
    {
        parent::boot();

        $this->registerMetrics();
        $this->rebindBrandTimezones();
    }

    /**
     * Platform binds a default `BrandTimezones` (the application zone) so the
     * dashboard can ask for a brand's zone without importing Messaging; the
     * brand's own zone is Messaging's setting, so this module rebinds it.
     * Done once the application has booted: providers register in package
     * order — messaging before platform — so a bind made while registering or
     * booting would be overwritten by Platform's default. Resolved per
     * request (`bind`, not `singleton`): the resolver holds no state.
     */
    private function rebindBrandTimezones(): void
    {
        $this->app->booted(fn () => $this->app->bind(BrandTimezones::class, ResolveBrandTimezone::class));
    }

    protected function registerBindings(): void
    {
        // Boot-time registrations only, safe for a long-lived worker to share
        // across requests — the same reasoning Platform applies to its own
        // registries (NavigationRegistry, SlotRegistry).
        $this->app->singleton(TemplateRegistry::class);
        $this->app->singleton(TopicRegistry::class);
        // #649 AP3 (D-NTF-02): notice types and subjects, declared at boot.
        $this->app->singleton(NoticeTypeRegistry::class);

        // D-NTF-10: the operator's weekly pattern plus overrides (#649 AP6).
        $this->app->bind(OnCallRoster::class, StoredOnCallRoster::class);
        $this->app->tag([MessagingImportSummary::class], 'konventix.import-summary');

        // Never a singleton holding a brand (ADR-0010, Octane): a worker
        // sends mail for many brands over its lifetime, so this is scoped —
        // forgotten between requests/jobs, resolved fresh for the next one.
        $this->app->scoped(BrandMailIdentityResolver::class);

        // #562: both read a settings row; forgotten between requests and jobs
        // (Octane), resolved at call time by the channel and the collector.
        $this->app->scoped(OperatorBounceMailboxSettings::class);
        $this->app->scoped(BounceMailboxes::class);

        // #562: the only IMAP implementation; tests bind an in-memory fake.
        $this->app->bind(BounceInboxFactory::class, WebklexBounceInboxFactory::class);

        // Channel drivers resolve through the map (ADR-0041): adding a
        // channel is one register() line.
        $this->app->singleton(ChannelMap::class, function (): ChannelMap {
            $map = new ChannelMap;
            $map->register(Channel::Mail, MailChannel::class);
            $map->register(Channel::InApp, InAppChannel::class);
            $map->register(Channel::Push, PushChannel::class);

            return $map;
        });

        // Kept for anything resolving the bare contract; the pipeline
        // itself selects per envelope through ChannelMap.
        $this->app->bind(MessageChannel::class, MailChannel::class);

        // The web-push wire seam (ADR-0041 point 7): resolved only when a
        // push envelope actually delivers, so an unconfigured deployment
        // fails loudly at send time — never at boot.
        $this->app->bind(PushSender::class, function (): PushSender {
            $publicKey = config('services.webpush.public_key');
            $privateKey = config('services.webpush.private_key');

            if (! is_string($publicKey) || $publicKey === '' || ! is_string($privateKey) || $privateKey === '') {
                throw new RuntimeException(
                    'Web push is not configured: set VAPID_PUBLIC_KEY/VAPID_PRIVATE_KEY (generate with `php artisan messaging:vapid-keys`).',
                );
            }

            return new WebPushSender(
                publicKey: $publicKey,
                privateKey: $privateKey,
                subject: (string) config('services.webpush.subject'),
            );
        });
    }

    /**
     * The operator console's mail-settings screen (ADR-0028): sender
     * identity and transport are Messaging-owned config data, so the nav
     * entry is Messaging's to contribute (ADR-0003). Each entry names the
     * Query of its target page (ADR-0015): it is visible to whoever holds
     * that Query's capability, the same permission the entry used to name.
     */
    protected function registerNavigation(): void
    {
        $registry = $this->app->make(NavigationRegistry::class);

        $registry->add(
            new NavigationItem(
                module: 'messaging',
                label: 'Mail settings',
                url: '/admin/mail-settings',
                icon: 'mail',
                order: 40,
                query: MailSettingsQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
        );

        // ADR-0048 decision 6: the delivery log, gated on merely seeing
        // that a message was sent — reading its content and resending it
        // are separate capabilities the screen itself checks per action.
        $registry->add(
            new NavigationItem(
                module: 'messaging',
                label: 'Messages',
                url: '/admin/messages',
                icon: 'send',
                order: 41,
                query: MessageLogQuery::class,
                area: NavigationItem::AREA_ADMIN,
                shortcut: 'm',
            ),
        );

        // ADR-0048 decisions 4 and 6 (Task 8): the template editor —
        // rewriting a mail per brand is its own capability, separate from
        // merely seeing what was sent.
        $registry->add(
            new NavigationItem(
                module: 'messaging',
                label: 'Message templates',
                url: '/admin/messages/templates',
                icon: 'layout-template',
                order: 42,
                query: TemplateOverridesQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
        );

        // #562 A8: the Sperrliste — listing and lifting suppressions is one
        // capability (D28).
        $registry->add(
            new NavigationItem(
                module: 'messaging',
                label: 'Suppression list',
                url: '/admin/suppressions',
                icon: 'mail-x',
                order: 43,
                query: SuppressionsQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
        );

        // #649 AP3: who is paged for each notice type (D-NTF-01..05);
        // operator-only, shown to whoever may run the page's Query.
        $registry->add(
            new NavigationItem(
                module: 'messaging',
                label: 'Notification chains',
                url: '/admin/notifications/chains',
                icon: 'workflow',
                order: 44,
                query: NoticeChainSettingsQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
            // #649 AP6: the roster behind a stage's "on call" target.
            new NavigationItem(
                module: 'messaging',
                label: 'On call',
                url: '/admin/notifications/on-call',
                icon: 'phone-call',
                order: 45,
                query: OnCallRosterQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
        );
    }

    /**
     * "Mails versendet" in the console dashboard's community zone (#504):
     * offered to whoever may run `MailsSentQuery` (`messaging.view-message-log`);
     * "Mail budgets" in the operator zone, for operator users who may run
     * `MailSettingsQuery`.
     */
    protected function registerDashboardCards(DashboardCards $cards): void
    {
        $cards->add(new DashboardCard(
            key: 'messaging.mails-sent',
            module: 'messaging',
            zone: DashboardCard::ZONE_COMMUNITY,
            component: 'messaging/dashboard/MailsSentCard',
            endpoint: 'admin.dashboard.messaging.mails-sent',
            query: MailsSentQuery::class,
            order: 30,
        ));

        // Step 5 (R70): the operator-wide budget plus one per own transport.
        $cards->add(new DashboardCard(
            key: 'messaging.mail-quota',
            module: 'messaging',
            zone: DashboardCard::ZONE_OPERATOR,
            component: 'messaging/dashboard/MailQuotaCard',
            endpoint: 'admin.dashboard.messaging.mail-quota',
            query: MailSettingsQuery::class,
            order: 10,
        ));
    }

    /**
     * The recipient read model projects from Identity's account events
     * (SPEC.md "Consumes", ADR-0004) — plus the two intent events
     * (ADR-0041 point 8): `AnnouncementPublished` and `DunningLevelRaised`
     * deliberately address Messaging without naming a template, so for
     * exactly these the listener lives here. Everything else keeps the
     * rule: a module that wants a message sends one.
     */
    protected function registerListeners(): void
    {
        Event::listen(UserRegistered::class, ProjectRecipient::class);
        Event::listen(UserProfileUpdated::class, ProjectRecipient::class);

        Event::listen(AnnouncementPublished::class, SendAnnouncementNotifications::class);
        Event::listen(DunningLevelRaised::class, SendDunningNotice::class);

        // #413: a reply to my comment. Platform's ReplyNotices decides who is
        // told; the listener only sends, once per reply.
        Event::listen(CommentPosted::class, [NotifyAuthorOfReply::class, 'handlePosted']);
        Event::listen(CommentModerated::class, [NotifyAuthorOfReply::class, 'handleModerated']);

        // Compliance publishes the delivery log's retention period
        // (D-CPL-01); Messaging is the module that deletes its own rows.
        Event::listen(RetentionPeriodElapsed::class, PruneDeliveryLog::class);
        $this->app->make(RetentionCategoryRegistry::class)->register(PruneDeliveryLog::CATEGORY, RetentionClockStart::RecordAge);

        // ADR-0059: Messaging's own metrics, from its own events.
        Event::listen([MessageDelivered::class, MessageFailed::class, MessageSuppressed::class], RecordMessageMetrics::class);
        Event::listen(MessageBounced::class, RecordBounceMetrics::class);

        // #285: inbox, delivery log, devices and preferences follow an
        // account merge, inside the merge transaction. Ungated.
        Event::listen(AccountsMerged::class, MoveMessagingDataOnAccountsMerged::class);
    }

    /**
     * The topics behind the intent events (ADR-0041 point 8): Messaging
     * owns their interpretation, so it also declares their policy.
     * Announcements are preference-gated and digestable; a payment
     * reminder offers no opt-out — only the mail suppression list applies.
     */
    protected function registerMessageTopics(): void
    {
        $topics = $this->app->make(TopicRegistry::class);

        $topics->register(new Topic(
            key: 'content.announcements',
            label: 'Announcements',
            defaultChannels: [Channel::InApp, Channel::Push, Channel::Mail],
            suppressible: true,
            digestable: true,
        ));

        $topics->register(new Topic(
            key: 'commerce.dunning',
            label: 'Payment reminders',
            defaultChannels: [Channel::Mail],
            suppressible: false,
        ));

        // #413: a reply to my comment. In-app by default; mail and push (#433) are offered and off
        // until the person turns them on; mail replies are digestable, the in-app row is not.
        $topics->register(new Topic(
            key: 'interactions.replies',
            label: 'Replies to my comments',
            defaultChannels: [Channel::InApp],
            suppressible: true,
            digestable: true,
            optInChannels: [Channel::Mail, Channel::Push],
            immediateChannels: [Channel::InApp],
        ));
    }

    /**
     * The templates Messaging itself owns: the digest that carries several
     * coalesced held messages (ADR-0041 point 5), and the wording behind
     * the two intent events (point 8) — announcement and dunning notice.
     * English is the default locale (ADR-0068); the German maps address
     * the reader as du.
     */
    protected function registerMessageTemplates(): void
    {
        $registry = $this->app->make(TemplateRegistry::class);

        // The full text (#354) prints as escaped paragraphs of lines. The
        // loop sits inside `@isset`: a row held (digest, quiet hours, quota)
        // or resent from before the paragraphs existed is re-rendered from
        // its stored payload, which has no such key.
        $registry->register(new MessageTemplate(
            key: 'messaging.announcement',
            subjects: [
                'de' => '{{ $title }}',
                'en' => '{{ $title }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Neue Ankündigung: <strong>{{ $title }}</strong></p>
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
                'en' => <<<'BLADE'
                    <p>New announcement: <strong>{{ $title }}</strong></p>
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
                    <p><a href="{{ $url }}">Read the article</a></p>
                    @endif
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'title' => 'Neue Programmpunkte veröffentlicht',
                'url' => 'https://sxlan.example/news/neue-programmpunkte',
                'paragraphs' => [
                    ['Die Türen öffnen um 12 Uhr.'],
                    ['Bring dein Netzwerkkabel mit.', 'Strom gibt es am Platz.'],
                ],
            ],
        ));

        $registry->register(new MessageTemplate(
            key: 'messaging.dunning-notice',
            subjects: [
                'de' => 'Zahlungserinnerung {{ $level }} zur Rechnung {{ $invoiceNumber }}',
                'en' => 'Payment reminder {{ $level }} for invoice {{ $invoiceNumber }}',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo {{ $recipientName }},</p>
                    <p>die Rechnung <strong>{{ $invoiceNumber }}</strong> über
                    <strong>{{ $totalGross }} {{ $currency }}</strong> war am
                    <strong>{{ $dueOn }}</strong> fällig und ist seit
                    {{ $daysOverdue }} Tagen offen.</p>
                    <p>Bitte begleiche den Betrag unter Angabe der
                    Rechnungsnummer. Sollte deine Zahlung bereits unterwegs sein,
                    betrachte diese Erinnerung als gegenstandslos.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Dear {{ $recipientName }},</p>
                    <p>invoice <strong>{{ $invoiceNumber }}</strong> for
                    <strong>{{ $totalGross }} {{ $currency }}</strong> was due on
                    <strong>{{ $dueOn }}</strong> and has been outstanding for
                    {{ $daysOverdue }} days.</p>
                    <p>Please settle the amount quoting the invoice number. If
                    your payment is already on its way, kindly disregard this
                    reminder.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'recipientName' => 'Erika Musterfrau',
                'invoiceNumber' => 'RE-2026-0142',
                'level' => 2,
                'daysOverdue' => 14,
                'totalGross' => '35.70',
                'currency' => 'EUR',
                'dueOn' => '28.08.2026',
            ],
        ));

        $registry->register(new MessageTemplate(
            key: 'messaging.digest',
            subjects: [
                'de' => '{{ $count }} neue Benachrichtigungen',
                'en' => '{{ $count }} new notifications',
            ],
            bodies: [
                // Round 4 Task 27: an item is `{subject, url}`, so a digested
                // message keeps its own link. `@if` over the item's `url` is
                // inside `TemplateOverrideGuard`'s allow-list (a payload
                // field with index access), which is what lets an operator
                // round-trip this default through the template editor.
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>während du nicht online warst, gab es {{ $count }} neue Benachrichtigungen:</p>
                    <ul>
                    @foreach ($items as $item)
                        <li>
                        @if ($item['url'])
                        <a href="{{ $item['url'] }}">{{ $item['subject'] }}</a>
                        @else
                        {{ $item['subject'] }}
                        @endif
                        </li>
                    @endforeach
                    </ul>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>while you were away there were {{ $count }} new notifications:</p>
                    <ul>
                    @foreach ($items as $item)
                        <li>
                        @if ($item['url'])
                        <a href="{{ $item['url'] }}">{{ $item['subject'] }}</a>
                        @else
                        {{ $item['subject'] }}
                        @endif
                        </li>
                    @endforeach
                    </ul>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'count' => 3,
                'items' => [
                    ['subject' => 'Neue Ankündigung: Programm steht', 'url' => 'https://sxlan.example/news/programm-steht'],
                    ['subject' => 'Zahlungserinnerung RE-2026-0142', 'url' => null],
                    ['subject' => 'Deine Anmeldung ist bestätigt', 'url' => null],
                ],
            ],
        ));

        // #413: the reply notice; its listener is Listeners\NotifyAuthorOfReply.
        $registry->register(new MessageTemplate(
            key: 'messaging.comment-reply',
            subjects: [
                'de' => 'Antwort von {{ $replierHandle }} auf deinen Kommentar',
                'en' => 'Reply from {{ $replierHandle }} to your comment',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>{{ $replierHandle }} hat auf deinen Kommentar bei „{{ $subjectLabel }}“ geantwortet:</p>
                    <blockquote>{{ $excerpt }}</blockquote>
                    @if ($url)
                    <p><a href="{{ $url }}">Zur Unterhaltung</a></p>
                    @endif
                    BLADE,
                'en' => <<<'BLADE'
                    <p>{{ $replierHandle }} replied to your comment on “{{ $subjectLabel }}”:</p>
                    <blockquote>{{ $excerpt }}</blockquote>
                    @if ($url)
                    <p><a href="{{ $url }}">Open the conversation</a></p>
                    @endif
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'replierHandle' => 'erika',
                'subjectLabel' => 'Summer LAN 2026',
                'excerpt' => 'Das Foto vom Aufbau ist klasse.',
                'url' => 'https://sxlan.example/galleries/summer-lan#comment-01K5MZ6V4N8YQ2W3J7R9T1X0AB',
            ],
        ));

        // #649 AP3 (D-NTF-07): the daily summary of a notice type that ships
        // no summary builder of its own — one line per recorded notice.
        $registry->register(new MessageTemplate(
            key: 'messaging.notice-summary',
            subjects: [
                'de' => '{{ $typeLabel }}: {{ $count }} seit gestern',
                'en' => '{{ $typeLabel }}: {{ $count }} since yesterday',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>seit der letzten Zusammenfassung gab es {{ $count }} Meldungen „{{ $typeLabel }}“:</p>
                    <ul>
                    @foreach ($items as $item)
                        <li>
                        @if ($item['url'])
                        <a href="{{ $item['url'] }}">{{ $item['subject'] }}</a>
                        @else
                        {{ $item['subject'] }}
                        @endif
                        </li>
                    @endforeach
                    </ul>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>since the last summary there were {{ $count }} notices “{{ $typeLabel }}”:</p>
                    <ul>
                    @foreach ($items as $item)
                        <li>
                        @if ($item['url'])
                        <a href="{{ $item['url'] }}">{{ $item['subject'] }}</a>
                        @else
                        {{ $item['subject'] }}
                        @endif
                        </li>
                    @endforeach
                    </ul>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: [
                'typeLabel' => 'Zahlung fehlgeschlagen',
                'count' => 2,
                'items' => [
                    ['subject' => 'Bestellung 9R1RC1KP', 'url' => 'https://admin.sxlan.example/admin/orders/01k8z0'],
                    ['subject' => 'Bestellung F92AZ4B3', 'url' => null],
                ],
            ],
        ));

        // Task 8 (ADR-0048 decisions 4/6): what "Send test mail to me"
        // actually sends — an operator confirming a brand's sender identity
        // and layout render, not a template any domain event triggers.
        $registry->register(new MessageTemplate(
            key: 'messaging.test-mail',
            subjects: [
                'de' => 'Testnachricht von {{ $brandName }}',
                'en' => 'Test message from {{ $brandName }}',
            ],
            bodies: [
                'de' => '<p>Dies ist eine Testnachricht von {{ $brandName }}, gesendet am {{ $date }}.</p>',
                'en' => '<p>This is a test message from {{ $brandName }}, sent on {{ $date }}.</p>',
            ],
            defaultLocale: 'en',
            sample: ['brandName' => 'SXLan', 'date' => '28.08.2026'],
        ));
    }

    /**
     * The digest sweep (ADR-0041 point 5), every minute — hold windows are
     * minute-granular, and an idle sweep is one indexed query. Registered
     * explicitly: modular auto-discovers nothing under a module's
     * `src/Console`, and a sweep that silently failed to register would
     * look like "nothing is held" rather than like a bug.
     */
    protected function registerSchedule(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                CompareTemplateEnginesCommand::class,
                FlushHeldMessagesCommand::class,
                GenerateVapidKeysCommand::class,
                IngestBounceCommand::class,
                CollectBouncesCommand::class,
                AdvanceNoticesCommand::class,
                SendNoticeSummariesCommand::class,
            ]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(FlushHeldMessagesCommand::class)->everyMinute();

            // #649 AP3: the notice chains' tick, every minute like Support's
            // escalation. withoutOverlapping: a slow minute must not let a
            // second tick race the same rows (10 minutes, so a crashed tick
            // cannot hold the lock for the default day); the runner's row lock
            // and unique stage row are the second line. The daily summaries
            // run hourly so each brand's 08:00 is met in its own zone
            // (D-NTF-07); their claimed entries are the second line there.
            $schedule->command(AdvanceNoticesCommand::class)->everyMinute()->withoutOverlapping(10);
            $schedule->command(SendNoticeSummariesCommand::class)->hourly()->withoutOverlapping(30);

            // #562 D20: the lock expires after 15 minutes, not the default
            // 24 hours, so a killed run cannot stop collection for a day; the
            // run itself stops taking mail after `run_budget_seconds`.
            $schedule->command(CollectBouncesCommand::class)->everyFiveMinutes()->onOneServer()->withoutOverlapping(15);
        });
    }

    /**
     * Messaging's metrics (ADR-0059): catalogue entries here, listeners
     * below.
     */
    /**
     * ADR-0059: counters in the catalogue, the mail-quota gauges answered
     * by `MessagingGauges` at scrape time.
     */
    protected function registerMetrics(): void
    {
        $this->app->make(MetricCatalog::class)->register(...MessagingMetrics::definitions());

        Prometheus::registerCollectorClasses([MessagingGauges::class]);
    }

    /**
     * Everything here is a way to reach a person, so deletion is unusually
     * thorough — except suppressions, which exist to keep NOT sending.
     */
    protected function registerGdprExporters(): void
    {
        $this->app->make(GdprHandlerRegistry::class)->register(new MessagingGdprHandler);
    }

    /**
     * D-MCP-05 (ADR-0096): the four read-only `/v1` endpoints as MCP tools
     * (#665). Nothing here sends, retries or edits: no resend, test mail,
     * suppression change, template edit, notice chain or transport setting
     * has an endpoint, so none has a tool. The log, one message and the
     * Sperrliste answer people's addresses and are `personalData`, so a call
     * is recorded with the person and the client. No tool returns a mail's
     * subject, text or payload, or a template's text.
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(
            new McpToolSpec('list_messages', 'messaging', 'api.v1.messaging.messages.index', 'List the mail delivery log: recipient, template, status, times', 'Metadata only, newest first; never a mail\'s text.', personalData: true),
            new McpToolSpec('get_message', 'messaging', 'api.v1.messaging.messages.show', 'Show one delivery\'s metadata and resends', 'Never the subject or text.', personalData: true),
            new McpToolSpec('list_suppressions', 'messaging', 'api.v1.messaging.suppressions.index', 'List the addresses a brand does not send mail to', personalData: true),
            new McpToolSpec('list_message_templates', 'messaging', 'api.v1.messaging.templates.index', 'List mail template keys and whether the brand overrode them', 'Keys only, no text.'),
            new McpToolSpec('get_mail_quota', 'messaging', 'api.v1.messaging.mail-quota.show', 'Show the brand\'s mail sending budget'),
        );
    }
}
