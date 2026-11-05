<?php

declare(strict_types=1);

namespace Konventix\Content\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Content\Blocks\Types\LatestNewsBlock;
use Konventix\Content\Console\PublishScheduledEntriesCommand;
use Konventix\Content\Data\AnnouncementsCardData;
use Konventix\Content\Enums\Permission;
use Konventix\Content\Gdpr\ContentGdprHandler;
use Konventix\Content\Hub\AnnouncementsCard;
use Konventix\Content\Interactions\EntrySubjectType;
use Konventix\Content\Listeners\MoveContentDataOnAccountsMerged;
use Konventix\Content\Listeners\ProjectAuthor;
use Konventix\Content\Queries\EntriesQuery;
use Konventix\Content\Search\ContentEntrySearchSource;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Data\ActiveEventData;
use Konventix\Platform\Hub\HubCard;
use Konventix\Platform\Hub\HubRegistry;
use Konventix\Platform\Interactions\SubjectTypeRegistry;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Mcp\McpToolSpec;
use Konventix\Platform\Modules\ModuleServiceProvider;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Platform\Search\SearchRegistry;

/**
 * Core module: always active for every brand, never gated.
 *
 * Whether *comments* are allowed is a per-brand setting inside this module,
 * not a Pennant activation gate — the distinction matters because a setting
 * has no bearing on which routes and listeners exist.
 */
class ContentServiceProvider extends ModuleServiceProvider
{
    protected bool $gateable = false;

    public static function moduleName(): string
    {
        return 'content';
    }

    /**
     * **Content Editor** writes and edits entries; it does not publish them
     * (D-CNT-10, #135). Authoring and publishing are separate capabilities
     * (see `Permission`), and the console already gates the publish
     * transitions on their own, so the default set lists `ViewEntries` and
     * `ManageEntries` explicitly instead of spreading `Permission::cases()`,
     * which would hand a case added later to every editor unasked.
     * `PublishEntries` stays with Brand Admin (everything) and with any role
     * an operator grants it to.
     *
     * `permissions:sync` narrows a Content Editor that still equals the shipped
     * default and leaves one an operator saved through the role editor
     * (`customized_at`) exactly as it is (ADR-0045), so a brand that wants its
     * editors to publish keeps that by saving the role once.
     *
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [
            DefaultRole::of('content.editor', 'Content Editor', Permission::ViewEntries, Permission::ManageEntries),
        ];
    }

    /**
     * `parent::boot()` first — routes, listeners and blocks come from the
     * base class hooks; the rate limiter has no hook of its own.
     */
    public function boot(): void
    {
        parent::boot();

        $this->commands([PublishScheduledEntriesCommand::class]);

        $this->configureRateLimiting();
    }

    /**
     * A scheduled entry goes live within a minute of its moment (ruling
     * CN9). `withoutOverlapping(10)`: a slow announcement wave must not let
     * a second run start beside it, but the mutex only has to survive a
     * genuinely stuck run — ten minutes, not the default day, or a run killed
     * mid-way (OOM, pod eviction) would hold every later minute's promotion
     * back until tomorrow (the `competition:board-tick` precedent). Two runs
     * that do meet cannot announce a row twice either way: each row is
     * promoted under a row lock with its state re-read.
     * `callAfterResolving` so the scheduler is only built in the role that
     * runs it.
     */
    protected function registerSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(PublishScheduledEntriesCommand::class)->everyMinute()->withoutOverlapping(10);
        });
    }

    /**
     * An announcement's test send (#354): ten a minute per account — every
     * call is up to ten real mails. Named, so it is Content's own counter
     * rather than the one every unnamed `throttle:N,M` shares by account
     * (the `admission-console-check-in` precedent).
     *
     * Beside it, thirty *addresses* an hour per account
     * (`content-test-mail-addresses`), consumed by the controller by the
     * number of addresses rather than once per request: a test mail is
     * urgent and not bulk, so it is sent at once and not paced by the flush,
     * and ten sends a minute of ten addresses each would otherwise be 100
     * mails a minute against the shared quota.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('content-test-mail', fn (Request $request): Limit => Limit::perMinute(10)
            ->by('content-test-mail:'.($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown')));

        RateLimiter::for('content-test-mail-addresses', fn (Request $request): Limit => Limit::perHour(30)
            ->by('content-test-mail-addresses:'.($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'unknown')));
    }

    /**
     * Contributed to **Platform's** registry, the same way Event contributes
     * its hero and countdown blocks. Content owns the block type; Platform
     * owns pages, storage and rendering — there is no second block system.
     */
    protected function registerBlockTypes(): void
    {
        $this->app->make(BlockRegistry::class)->register(new LatestNewsBlock);
    }

    /**
     * The author read model (ADR-0004). Registered explicitly — modular event
     * discovery is off and must stay off (.ai/rules/listeners.md).
     */
    protected function registerListeners(): void
    {
        Event::listen(UserRegistered::class, ProjectAuthor::class);
        Event::listen(UserProfileUpdated::class, ProjectAuthor::class);
        // #285: authored entries follow an account merge. Ungated.
        Event::listen(AccountsMerged::class, MoveContentDataOnAccountsMerged::class);
    }

    /**
     * The reader's entry in the brand topbar, and the operator-console
     * entries (ADR-0029). Comment moderation lives in Platform's queue.
     */
    protected function registerNavigation(): void
    {
        $this->app->make(NavigationRegistry::class)->add(
            // The reader's entry point. No `permission`: `/news` is open to
            // anyone, and the entry has to be visible to a visitor with no
            // account for the page to be reachable at all.
            new NavigationItem(
                module: 'content',
                label: 'News',
                url: '/news',
                icon: 'newspaper',
                order: 20,
                area: NavigationItem::AREA_BRAND,
            ),
            new NavigationItem(
                module: 'content',
                label: 'Content',
                url: '/admin/content',
                icon: 'newspaper',
                order: 20,
                query: EntriesQuery::class,
                area: NavigationItem::AREA_ADMIN,
                shortcut: 'n',
            ),
        );
    }

    /**
     * What the organizers said today, on the live hub (D-HUB-05). Boot-time
     * and unconditional, like the navigation entries above — `HubRegistry`
     * gates by module activation and viewer capability when the hub renders
     * (ADR-0003).
     *
     * No `permission`: `/news` is open to anyone, so a card that teases it
     * has nothing narrower to ask for.
     *
     * `static fn` with `AnnouncementsCard` resolved inside it: the registry
     * is a singleton that outlives the request under Octane, and a closure
     * capturing `$this` would pin this provider — and its container — in the
     * worker for good (`.ai/rules/providers.md`).
     */
    protected function registerHub(): void
    {
        $this->app->make(HubRegistry::class)->add(new HubCard(
            module: 'content',
            key: 'content.announcements',
            label: 'Announcements',
            component: 'content/hub/AnnouncementsCard',
            payload: static fn (ActiveEventData $event, Authenticatable $user): AnnouncementsCardData => app(AnnouncementsCard::class)($event, $user),
            order: 20,
        ));
    }

    /**
     * News entries as comment subjects (ADR-0076), keeping their own
     * comments-enabled switch and audience.
     */
    protected function registerSubjectTypes(): void
    {
        $this->app->make(SubjectTypeRegistry::class)->register(new EntrySubjectType);
    }

    /**
     * Comment authorship is anonymized; the bodies stay, because a thread
     * others replied to is not one person's to rewrite.
     */
    protected function registerGdprExporters(): void
    {
        $this->app->make(GdprHandlerRegistry::class)->register(new ContentGdprHandler);
    }

    /**
     * Entries in the console search (#677, D-SRC-09), read through the
     * editorial list's own Query.
     */
    protected function registerSearchSources(SearchRegistry $registry): void
    {
        $registry->add(new ContentEntrySearchSource);
    }

    /**
     * D-MCP-05 (ADR-0096): the `/v1` endpoints of entries as MCP tools (#663).
     * No tool sends a test mail, edits comments or deletes: the endpoints do
     * not exist. Creating is not `destructive` (it has no upsert to overwrite
     * with); an update overwrites, and publishing and archiving cannot simply
     * be set back (mail already sent is not recalled, an archived entry has no
     * way out).
     *
     * The publish description says what the decision of 2026-11-05 means, since
     * it is the sentence a model reads before it acts.
     */
    protected function registerMcpTools(McpToolRegistry $tools): void
    {
        $tools->register(
            new McpToolSpec('list_content_entries', 'content', 'api.v1.content.entries.index', 'List the entries of a brand'),
            new McpToolSpec('get_content_entry', 'content', 'api.v1.content.entries.show', 'Read one entry with its text'),
            new McpToolSpec('create_content_entry', 'content', 'api.v1.content.entries.store', 'Create an entry as a draft', 'Always a draft; publishing is a separate call.'),
            new McpToolSpec('update_content_entry', 'content', 'api.v1.content.entries.update', 'Replace the content of an entry', 'Send the whole entry; its state is not touched.', true, true),
            new McpToolSpec('publish_content_entry', 'content', 'api.v1.content.entries.publish', 'Publish an entry now or at a set time', 'Public on the site. Sends no mail unless `notify` is true; `notify: true` on an announcement mails its whole notification audience, once, and cannot be recalled.', true, true),
            new McpToolSpec('unpublish_content_entry', 'content', 'api.v1.content.entries.unpublish', 'Take an entry, or its schedule, out of public view', null, false, true),
            new McpToolSpec('archive_content_entry', 'content', 'api.v1.content.entries.archive', 'Retire an entry for good; there is no way back', null, true, true),
        );
    }
}
