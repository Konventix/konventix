<?php

declare(strict_types=1);

namespace Konventix\Community\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Konventix\Admission\Events\ParticipantAdmitted;
use Konventix\Admission\Events\ParticipantHubAccessEnded;
use Konventix\Admission\Events\ParticipantPresenceChanged;
use Konventix\Community\Actions\PostMessage;
use Konventix\Community\Console\SweepExpiredRoomsCommand;
use Konventix\Community\Data\ShoutboxCardData;
use Konventix\Community\Events\MuteChanged;
use Konventix\Community\Events\PresenceChanged;
use Konventix\Community\Events\RoomLineRecorded;
use Konventix\Community\Events\RoomStateChanged;
use Konventix\Community\Events\ShoutboxMessagePosted;
use Konventix\Community\Events\ShoutboxMessageRemoved;
use Konventix\Community\Exceptions\ShoutboxWriteException;
use Konventix\Community\Gdpr\CommunityGdprHandler;
use Konventix\Community\Hub\ShoutboxCard;
use Konventix\Community\Interactions\ProfileSubjectType;
use Konventix\Community\Interactions\RoomMessageSubjectType;
use Konventix\Community\Listeners\BroadcastToRoom;
use Konventix\Community\Listeners\CloseRoomOnEventClosed;
use Konventix\Community\Listeners\FollowCompetitionRoomState;
use Konventix\Community\Listeners\FollowMatchRoomState;
use Konventix\Community\Listeners\Metrics\RecordShoutboxMetrics;
use Konventix\Community\Listeners\MoveCommunityDataOnAccountsMerged;
use Konventix\Community\Listeners\ProjectAdmissionBadge;
use Konventix\Community\Listeners\ProjectCommunityMember;
use Konventix\Community\Listeners\ProjectCommunityProfile;
use Konventix\Community\Listeners\ProjectEventParticipation;
use Konventix\Community\Listeners\ProjectEventSummary;
use Konventix\Community\Listeners\RecordGameChatLine;
use Konventix\Community\Listeners\RecordMatchTimeline;
use Konventix\Community\Listeners\RecordMinecraftChatLine;
use Konventix\Community\Listeners\RemoveEventParticipationOnRegistrationPurged;
use Konventix\Community\Metrics\CommunityMetrics;
use Konventix\Community\Models\Room;
use Konventix\Community\Presence\ConnectionState;
use Konventix\Community\Presence\RoomPresence;
use Konventix\Community\Profiles\CommunityProfileLinks;
use Konventix\Community\Queries\CommunityActivityQuery;
use Konventix\Community\Queries\ConnectionsQuery;
use Konventix\Community\Queries\HiddenProfilesQuery;
use Konventix\Community\Queries\OwnMembershipQuery;
use Konventix\Community\Rooms\AnnounceRoomStateChanges;
use Konventix\Community\Rooms\EventRoomSubject;
use Konventix\Community\Rooms\RoomActivityReader;
use Konventix\Competition\Events\CompetitionCancelled;
use Konventix\Competition\Events\CompetitionFinished;
use Konventix\Competition\Events\MatchCancelled;
use Konventix\Competition\Events\MatchFinished;
use Konventix\Competition\Events\MatchHistoryRecorded;
use Konventix\Competition\Events\MatchScheduled;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventConcluded;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventRescheduled;
use Konventix\GameOps\Events\GameChatReceived;
use Konventix\GameOps\Events\MinecraftChatReceived;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Events\BrandMembershipProfileUpdated;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Messaging\Topics\Topic;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Dashboard\DashboardCard;
use Konventix\Platform\Dashboard\DashboardCards;
use Konventix\Platform\Data\ActiveEventData;
use Konventix\Platform\Hub\HubCard;
use Konventix\Platform\Hub\HubRegistry;
use Konventix\Platform\Interactions\SubjectTypeRegistry;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Observability\MetricCatalog;
use Konventix\Platform\Rooms\RoomActivity;
use Konventix\Platform\Rooms\RoomSubjectRegistry;
use Konventix\Platform\Slots\SlotRegistry;
use Konventix\Platform\Users\ProfileLinks;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Events\RegistrationConfirmed;
use Konventix\Registration\Events\RegistrationPurged;
use Konventix\Registration\Events\RegistrationRejected;
use Konventix\Registration\Events\RegistrationSubmitted;

/**
 * Registers everything this module owns. Registration is unconditional and
 * happens at boot; whether the module is *active* is a per-brand Pennant gate
 * applied at four points — routes, navigation, UI slots, listeners (ADR-0003).
 *
 * Never move any of this wiring into a central provider.
 */
class CommunityServiceProvider extends ModuleServiceProvider
{
    /** The desk's cap across all rooms, per account (`room-desk-post`). */
    private const int DESK_POSTS_PER_MINUTE = 120;

    /**
     * The module's Pennant feature name and route-middleware key.
     */
    public static function moduleName(): string
    {
        return 'community';
    }

    /**
     * `parent::boot()` first — it loads the route files that will name
     * `throttle:shoutbox-post`, and the limiter itself is resolved per
     * request rather than at registration (Support's and Commerce's named
     * limiters are the same shape). The metric catalogue and the console
     * command are the two things the base class has no hook for, the same
     * reasoning `AdmissionServiceProvider` gives.
     */
    public function boot(): void
    {
        parent::boot();

        $this->configureRateLimiting();
        $this->registerMetrics();

        // One observer pushes every lock/close/reopen, whichever path moved
        // the room (spec A5). See `AnnounceRoomStateChanges` for the contract.
        Room::observe(AnnounceRoomStateChanges::class);

        // The chat rooms' retention sweep (design §7, spec A7.4), scheduled in
        // registerSchedule() and runnable by hand from docs/operations.md.
        $this->commands([
            SweepExpiredRoomsCommand::class,
        ]);
    }

    /**
     * Community's metrics (ADR-0059): catalogue entry here, recorders in
     * registerListeners() — `RecordShoutboxMetrics` for posted lines and
     * `BroadcastToRoom`, which counts the broadcast where it is sent.
     */
    protected function registerMetrics(): void
    {
        $this->app->make(MetricCatalog::class)->register(...CommunityMetrics::definitions());
    }

    /**
     * A closed room's retention clock (design §7, D-COM-05: 30 days for an
     * event room; competition 30, match 90 — spec A7.4) runs out by the
     * calendar, not by an event anybody emits, so a sweep has to notice.
     * Daily is ample for a clock measured in days; `withoutOverlapping()`
     * because a run that deletes a large wall must not stack a second pass
     * on the same rooms. `callAfterResolving` so the scheduler is only built
     * in the role that runs it (the base class hook's own reasoning).
     */
    protected function registerSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(SweepExpiredRoomsCommand::class)->daily()->withoutOverlapping(60);
        });
    }

    /**
     * `scoped()`, not `singleton()`: this application runs on Octane, where
     * a singleton survives every request a worker ever serves
     * (`.ai/rules/providers.md`). `ConnectionState` holds nothing on `$this`
     * today — it resolves its Redis connection per call — and the scoped
     * binding is what keeps it that way if somebody later reaches for a
     * memo, because a scoped instance is forgotten between requests.
     *
     * Bound rather than left to auto-resolution so that the binding, and
     * therefore the lifetime rule, is written down somewhere.
     */
    protected function registerBindings(): void
    {
        $this->app->scoped(ConnectionState::class);
        $this->app->scoped(RoomActivity::class, RoomActivityReader::class);
        $this->app->bind(ProfileLinks::class, CommunityProfileLinks::class);
    }

    /**
     * The coarse half of D-COM-09's budget: 5 messages per 10 seconds,
     * keyed on the account so a LAN hall behind one NAT address does not
     * share one.
     *
     * **The exact axis lives in `PostMessage` and has to**, because the
     * rule is per person *per room* and only the Action has resolved which
     * room — the compose box posts to the participant's own running event
     * (D-COM-03), it never names a room. This limiter is the outer net that
     * refuses a flood before it reaches a controller; the Action is what
     * refuses a caller who skipped the route entirely (spec §6). Both read
     * the same two constants, so the two halves cannot drift apart.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('shoutbox-post', fn (Request $request): Limit => Limit::perSecond(
            PostMessage::MAX_PER_WINDOW,
            PostMessage::WINDOW_SECONDS,
        )->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown'))
            // The same refusal `PostMessage` throws, at 429: whichever half
            // of the budget refuses, the compose box reads one body — the
            // participant's sentence on `body` and the countdown's seconds.
            ->response(static fn (Request $request, array $headers): JsonResponse => ShoutboxWriteException::tooManyMessages(
                (int) ($headers['Retry-After'] ?? PostMessage::WINDOW_SECONDS),
            )->toJsonResponse(429)->withHeaders($headers)));

        // The console's desk posts (`admin.rooms.post`): one account that
        // answers into many match rooms at once ("server ready" in twenty
        // rooms) must not share the participants' budget. Still per account
        // and still bounded; `PostMessage`'s per-room budget applies as
        // always (final review M5).
        RateLimiter::for('room-desk-post', fn (Request $request): Limit => Limit::perMinute(
            self::DESK_POSTS_PER_MINUTE,
        )->by('room-desk-post:'.(string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown'))
            ->response(static fn (Request $request, array $headers): JsonResponse => ShoutboxWriteException::tooManyMessages(
                (int) ($headers['Retry-After'] ?? PostMessage::WINDOW_SECONDS),
            )->toJsonResponse(429)->withHeaders($headers)));

        // Connect's writes (#655): a coarse per-minute net per account. The
        // real budget, 30 new requests a day, is `RequestConnection`'s.
        RateLimiter::for('community-connect', fn (Request $request): Limit => Limit::perMinute(20)
            ->by('community-connect:'.(string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown')));

        // The presence heartbeat: one a minute, plus a flip when a tab is
        // hidden or shown (#324). Per account — two tabs and a hub card share
        // the budget, and a 429 is something the client simply ignores.
        RateLimiter::for('community-presence', fn (Request $request): Limit => Limit::perMinute(RoomPresence::MAX_BEATS_PER_MINUTE)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown')));
    }

    /**
     * The live hub's shoutbox card (design §8): the last few lines and an
     * inline compose box, for the admitted participants the hub is for.
     * Order 30, after Admission's ticket and Agenda's "Jetzt / Gleich" —
     * the code the door scans and what is on come first.
     *
     * No `permission`: reading the wall is admission, not a capability
     * (D-COM-03), and the hub renders only for an admitted member. The
     * registry hides the card on a brand with `community` off (ADR-0003).
     *
     * `static fn`, and `ShoutboxCard` resolved inside it: the registry is a
     * singleton that outlives the request under Octane
     * (`.ai/rules/providers.md`).
     */
    protected function registerHub(): void
    {
        $this->app->make(HubRegistry::class)->add(new HubCard(
            module: 'community',
            key: 'community.shoutbox',
            label: 'Shoutbox',
            component: 'community/hub/ShoutboxCard',
            payload: static fn (ActiveEventData $event, Authenticatable $user): ShoutboxCardData => app(ShoutboxCard::class)($event, $user),
            order: 30,
        ));
    }

    /**
     * The community profile read models (ADR-0004). Registered explicitly —
     * modular event discovery is off and must stay off
     * (.ai/rules/listeners.md). `ProjectCommunityMember` gates itself on the
     * event's brand; `ProjectCommunityProfile` does not, because
     * `community_profiles` is operator-wide (ADR-0016).
     * `ProjectEventParticipation` (ADR-0052 §3) gates itself the same way as
     * `ProjectCommunityMember`, on the Registration event's own brand, and
     * is registered for all four events it consumes.
     * `ProjectAdmissionBadge` (design §4.5, ADR-0067 decision 2) gates
     * itself the same way, on the Admission event's own brand, and is
     * registered for the three participant events it consumes —
     * `ParticipantAdmissionReplaced` deliberately excluded, see its own
     * docblock.
     *
     * `CloseRoomOnEventClosed` (design §7) is not gated on the module (#428)
     * and starts the retention clock on `EventConcluded` and on
     * `EventCancelled` — a cancelled event never concludes, and its room
     * would otherwise never be swept. `BroadcastToRoom` is registered
     * **first** for both shoutbox events, so the room hears about a change
     * before any other listener reacts to it — see its docblock for why it,
     * and not the framework's `ShouldRescue`, sends the broadcast; the same
     * listener sends `RoomLineRecorded`, a line a listener (not a person)
     * stored. `RecordMatchTimeline`, `FollowMatchRoomState` and
     * `FollowCompetitionRoomState` mirror Competition's match and
     * competition events into the rooms (spec A3.4), each gating itself on
     * the event's brand.
     */
    protected function registerListeners(): void
    {
        Event::listen(UserRegistered::class, ProjectCommunityProfile::class);
        Event::listen(UserProfileUpdated::class, ProjectCommunityProfile::class);
        Event::listen(BrandMembershipProfileUpdated::class, ProjectCommunityMember::class);
        Event::listen(RegistrationSubmitted::class, ProjectEventParticipation::class);
        Event::listen(RegistrationConfirmed::class, ProjectEventParticipation::class);
        Event::listen(RegistrationCancelled::class, ProjectEventParticipation::class);
        Event::listen(RegistrationRejected::class, ProjectEventParticipation::class);
        // D-CHK-06: the row of a purged abandoned checkout goes with it.
        Event::listen(RegistrationPurged::class, RemoveEventParticipationOnRegistrationPurged::class);
        Event::listen(ParticipantAdmitted::class, ProjectAdmissionBadge::class);
        Event::listen(ParticipantPresenceChanged::class, ProjectAdmissionBadge::class);
        Event::listen(ParticipantHubAccessEnded::class, ProjectAdmissionBadge::class);
        // The events Community knows (final review C1/I1): before the room
        // listeners, so a room created in the same breath finds its event.
        Event::listen(EventCreated::class, [ProjectEventSummary::class, 'handleCreated']);
        Event::listen(EventRescheduled::class, [ProjectEventSummary::class, 'handleRescheduled']);
        Event::listen(ParticipantAdmitted::class, [ProjectEventSummary::class, 'handleAdmitted']);
        Event::listen(EventConcluded::class, [ProjectEventSummary::class, 'handleConcluded']);
        Event::listen(EventCancelled::class, [ProjectEventSummary::class, 'handleCancelled']);
        Event::listen(EventConcluded::class, [CloseRoomOnEventClosed::class, 'handleConcluded']);
        Event::listen(EventCancelled::class, [CloseRoomOnEventClosed::class, 'handleCancelled']);
        Event::listen(ShoutboxMessagePosted::class, BroadcastToRoom::class);
        Event::listen(ShoutboxMessageRemoved::class, BroadcastToRoom::class);
        Event::listen(RoomStateChanged::class, BroadcastToRoom::class);
        Event::listen(MuteChanged::class, BroadcastToRoom::class);
        Event::listen(PresenceChanged::class, BroadcastToRoom::class);
        Event::listen(ShoutboxMessagePosted::class, RecordShoutboxMetrics::class);
        Event::listen(RoomLineRecorded::class, BroadcastToRoom::class);
        Event::listen(MatchHistoryRecorded::class, RecordMatchTimeline::class);
        Event::listen(GameChatReceived::class, RecordGameChatLine::class);
        Event::listen(MinecraftChatReceived::class, RecordMinecraftChatLine::class);
        Event::listen(MatchScheduled::class, [FollowMatchRoomState::class, 'handleScheduled']);
        Event::listen(MatchFinished::class, [FollowMatchRoomState::class, 'handleFinished']);
        Event::listen(MatchCancelled::class, [FollowMatchRoomState::class, 'handleCancelled']);
        Event::listen(CompetitionFinished::class, [FollowCompetitionRoomState::class, 'handleFinished']);
        Event::listen(CompetitionCancelled::class, [FollowCompetitionRoomState::class, 'handleCancelled']);
        // #285: the person's rows and authored lines follow an account
        // merge, inside the merge transaction. Ungated (no brand).
        Event::listen(AccountsMerged::class, MoveCommunityDataOnAccountsMerged::class);
    }

    /**
     * The profile wall and the shoutbox line as interactions subjects
     * (ADR-0076): comments on a wall, reports on a line, both under the
     * visibility rules each always had.
     */
    protected function registerSubjectTypes(): void
    {
        $registry = $this->app->make(SubjectTypeRegistry::class);
        $registry->register(new ProfileSubjectType);
        $registry->register(new RoomMessageSubjectType);
    }

    /**
     * The event shoutbox's room kind (ADR-0078): Community answers for
     * `event`; Competition answers for `competition` and `match`.
     */
    protected function registerRoomSubjects(): void
    {
        $this->app->make(RoomSubjectRegistry::class)->register(new EventRoomSubject);
    }

    /**
     * The settings page's profile link and block notice (#110) and the room
     * panel on Competition's pages (spec A6). `static`, and the Query
     * resolved inside the closure: the registry is a singleton that outlives
     * the request (`.ai/rules/providers.md`).
     */
    protected function registerSlots(): void
    {
        $this->app->make(SlotRegistry::class)->add(
            slot: 'settings.profile',
            module: 'community',
            component: 'community/ProfileLinkCard',
            props: static function (array $context): array {
                $member = app(ActionDispatcher::class)->query(OwnMembershipQuery::class)->first();

                if ($member === null) {
                    return ['profileUrl' => null, 'hidden' => false, 'hiddenReason' => null];
                }

                $hidden = $member->isHidden();
                $username = $member->getAttribute('username');

                return [
                    'profileUrl' => $hidden || $username === null ? null : '/u/'.$username,
                    'hidden' => $hidden,
                    'hiddenReason' => $hidden ? $member->hidden_reason : null,
                ];
            },
            order: 10,
        );

        // The room panel on Competition's pages (spec A6): Competition
        // declares `competition.page.chat` and `competition.match.chat` and
        // decides who sees them; Community fills them with its own component
        // and endpoints. `static fn` and route() at render time — the registry
        // outlives the request under Octane.
        foreach (['competition.page.chat', 'competition.match.chat'] as $slot) {
            $this->app->make(SlotRegistry::class)->add(
                slot: $slot,
                module: 'community',
                component: 'community/rooms/RoomPanel',
                props: static function (array $context): array {
                    $route = ['kind' => (string) $context['kind'], 'subject' => (string) $context['subjectId']];

                    return [
                        'kind' => $route['kind'],
                        'subjectId' => $route['subject'],
                        'sideNames' => is_array($context['sideNames'] ?? null) ? $context['sideNames'] : [],
                        'messagesUrl' => route('community.rooms.messages', $route, absolute: false),
                        'postUrl' => route('community.rooms.messages.store', $route, absolute: false),
                        'readUrl' => route('community.rooms.read', $route, absolute: false),
                        'presenceUrl' => route('community.rooms.presence', $route, absolute: false),
                    ];
                },
            );
        }
    }

    /**
     * The owner's notice that a moderator acted on their profile (#110). In-app
     * only and not suppressible: it is the answer to "where did my page go".
     */
    protected function registerMessageTopics(): void
    {
        $topics = $this->app->make(TopicRegistry::class);

        $topics->register(new Topic(
            key: 'community.profile-moderated',
            label: 'Moderation of my profile',
            defaultChannels: [Channel::InApp],
            suppressible: false,
        ));

        // Connect (#655, ADR-0041/0048). In-app by default; mail is offered on
        // the preferences page and stays off until the person turns it on, the
        // conservative reading for a notice a stranger can trigger. Both can be
        // muted.
        $topics->register(new Topic(
            key: 'community.connect-request',
            label: 'Connection requests',
            defaultChannels: [Channel::InApp],
            optInChannels: [Channel::Mail],
        ));
        $topics->register(new Topic(
            key: 'community.connect-accepted',
            label: 'Accepted connection requests',
            defaultChannels: [Channel::InApp],
            optInChannels: [Channel::Mail],
        ));
    }

    protected function registerMessageTemplates(): void
    {
        $registry = $this->app->make(TemplateRegistry::class);

        $registry->register(new MessageTemplate(
            key: 'community.profile-blocked',
            subjects: [
                'de' => 'Dein Profil wurde gesperrt',
                'en' => 'Your profile has been blocked',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>ein Moderator von {{ $brandName }} hat dein Profil nach einer Meldung gesperrt. Niemand kann die Seite im Moment öffnen.</p>
                    <p>{{ $reasonLineDe }}</p>
                    <p>Wenn du das für einen Irrtum hältst, wende dich bitte an die Veranstalter von <a href="{{ $brandUrl }}">{{ $brandName }}</a>.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>a moderator of {{ $brandName }} has blocked your profile after a report. Nobody can open the page for now.</p>
                    <p>{{ $reasonLineEn }}</p>
                    <p>If you think this is a mistake, please get in touch with the organisers of <a href="{{ $brandUrl }}">{{ $brandName }}</a>.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: self::noticeSample(),
        ));

        $registry->register(new MessageTemplate(
            key: 'community.profile-fields-reset',
            subjects: [
                'de' => 'Teile deines Profils wurden zurückgesetzt',
                'en' => 'Parts of your profile have been reset',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>ein Moderator von {{ $brandName }} hat nach einer Meldung folgende Angaben deines Profils zurückgesetzt: {{ $fieldsDe }}.</p>
                    <p>{{ $reasonLineDe }}</p>
                    <p>Wenn du das für einen Irrtum hältst, wende dich bitte an die Veranstalter von <a href="{{ $brandUrl }}">{{ $brandName }}</a>.</p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>after a report, a moderator of {{ $brandName }} reset the following parts of your profile: {{ $fieldsEn }}.</p>
                    <p>{{ $reasonLineEn }}</p>
                    <p>If you think this is a mistake, please get in touch with the organisers of <a href="{{ $brandUrl }}">{{ $brandName }}</a>.</p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: self::noticeSample(),
        ));

        $registry->register(new MessageTemplate(
            key: 'community.connect-requested',
            subjects: [
                'de' => '{{ $handle }} möchte sich mit dir vernetzen',
                'en' => '{{ $handle }} wants to connect',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>{{ $handle }} möchte sich bei {{ $brandName }} mit dir vernetzen. Wenn du annimmst, seht ihr gegenseitig eure Social-Media-Namen und findet euch in der Kontaktliste.</p>
                    <p><a href="{{ $url }}">Anfrage beantworten: annehmen oder ablehnen</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>{{ $handle }} wants to connect with you on {{ $brandName }}. If you accept, you both see each other's social handles and find each other in your contact lists.</p>
                    <p><a href="{{ $url }}">Answer the request: accept or decline</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: self::connectSample(),
        ));

        $registry->register(new MessageTemplate(
            key: 'community.connect-accepted',
            subjects: [
                'de' => '{{ $handle }} hat deine Anfrage angenommen',
                'en' => '{{ $handle }} accepted your request',
            ],
            bodies: [
                'de' => <<<'BLADE'
                    <p>Hallo,</p>
                    <p>{{ $handle }} hat deine Vernetzungsanfrage bei {{ $brandName }} angenommen. Ihr seht jetzt gegenseitig eure Social-Media-Namen.</p>
                    <p><a href="{{ $url }}">Zu deinen Kontakten</a></p>
                    BLADE,
                'en' => <<<'BLADE'
                    <p>Hello,</p>
                    <p>{{ $handle }} accepted your connection request on {{ $brandName }}. You now see each other's social handles.</p>
                    <p><a href="{{ $url }}">Open your contacts</a></p>
                    BLADE,
            ],
            defaultLocale: 'en',
            sample: self::connectSample(),
        ));
    }

    /**
     * @return array<string, string>
     */
    private static function connectSample(): array
    {
        return [
            'brandName' => 'SXLan',
            'brandUrl' => 'https://sxlan.example',
            'url' => 'https://sxlan.example/my/contacts',
            'handle' => '@ada',
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function noticeSample(): array
    {
        return [
            'brandName' => 'SXLan',
            'brandUrl' => 'https://sxlan.example',
            'url' => 'https://sxlan.example/settings/profile',
            'reasonLineDe' => 'Grund: Beleidigung im Motto',
            'reasonLineEn' => 'Reason: insulting tagline',
            'fieldsDe' => 'Motto, Status-Emoji',
            'fieldsEn' => 'Tagline, Status emoji',
        ];
    }

    /** Community's card in the dashboard's community zone (step-5 §6, R72). */
    protected function registerDashboardCards(DashboardCards $cards): void
    {
        $cards->add(new DashboardCard(
            key: 'community.activity',
            module: 'community',
            zone: DashboardCard::ZONE_COMMUNITY,
            component: 'community/dashboard/CommunityActivityCard',
            endpoint: 'admin.dashboard.community.activity',
            query: CommunityActivityQuery::class,
            order: 20,
        ));
    }

    /**
     * The console's list of blocked profiles (#110), for whoever moderates
     * interactions — the capability the moderation queue itself needs.
     */
    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            new NavigationItem(
                module: 'community',
                label: 'Blocked profiles',
                url: '/admin/community/profiles',
                icon: 'ban',
                order: 23,
                query: HiddenProfilesQuery::class,
                area: NavigationItem::AREA_ADMIN,
            ),
            // The person's own contacts and requests (#655), in the account menu.
            new NavigationItem(
                module: 'community',
                label: 'My contacts',
                url: '/my/contacts',
                icon: 'contact',
                order: 30,
                query: ConnectionsQuery::class,
                area: NavigationItem::AREA_ACCOUNT,
            ),
        );
    }

    /**
     * The profile-wall shapes Task 9 built and ADR-0052's visibility/event-
     * participation additions — see `CommunityGdprHandler`'s class docblock
     * for the deletion order.
     */
    protected function registerGdprExporters(): void
    {
        $this->app->make(GdprHandlerRegistry::class)->register($this->app->make(CommunityGdprHandler::class));
    }

    /**
     * D-MCP-05 (ADR-0096): the three moderation reads as tools (#737). Every
     * write is API-only by the operator's decision: they silence people and
     * remove their words, so a model does not get them.
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(
            new McpToolSpec('get_shoutbox_desk', 'community', 'api.v1.community.shoutbox.show', 'Show an event\'s shoutbox desk: lock, mutes and latest lines', personalData: true),
            new McpToolSpec('get_room_lines', 'community', 'api.v1.community.rooms.lines', 'Read a competition or match room\'s lines', personalData: true),
            new McpToolSpec('list_hidden_profiles', 'community', 'api.v1.community.profiles.hidden', 'List the profiles blocked on a brand', personalData: true),
        );

        $why = 'Moderation write: API-only by operator decision, a model does not silence people or remove their words.';

        foreach ([
            'shoutbox.lock', 'shoutbox.unlock', 'shoutbox.messages.remove', 'shoutbox.mutes.store', 'shoutbox.mutes.destroy',
            'rooms.lock', 'rooms.unlock', 'rooms.remove', 'rooms.mute', 'profiles.block', 'profiles.unhide',
        ] as $route) {
            $tools->exempt('api.v1.community.'.$route, $why);
        }
    }
}
