<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Blocks\RendersGuestForm;
use Konventix\Platform\Blocks\StaticPageRenderer;
use Konventix\Platform\Caching\GuestPageCache;
use Konventix\Platform\Data\RenderedBlockData;
use Konventix\Platform\Hub\ActiveEventContext;
use Konventix\Platform\Hub\HubPage;
use Konventix\Platform\Interactions\InteractionsReader;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Pages\PageAccess;
use Konventix\Platform\Queries\PublicStaticPagesQuery;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Renders a brand's static page from its block list (ADR-0003 pattern: block
 * types come from the registry, so Platform renders blocks it has never heard
 * of). The block-list-to-props translation lives in {@see StaticPageRenderer}.
 *
 * Two routes, one rule: `/pages/{slug}` and the `/` landing route (host
 * `routes/web.php`, which renders a brand's `home`-slug page the same way)
 * both ask {@see PageAccess} whether this viewer may read the page. A
 * refusal on `/pages/{slug}` is a 404, never a login redirect — a redirect
 * would confirm the slug exists (the rule Content's audience set). On `/`
 * the refused viewer sees the Welcome fallback instead: the root of a site
 * always answers, and a 404 there would be a broken site, not a hidden page.
 *
 * A third route, `/home`, is the same landing page with one difference:
 * it never becomes the live hub. During an event whose operator turned the
 * switch on (D-HUB-04, design §7.3), `/` shows an admitted member the hub
 * page instead of the brand's home, and the logo in the topbar points at
 * `/home` so the plain page stays one click away. Whether the switch is on
 * travels on `ActiveEventData` itself (`hubReplacesHome`), so this
 * controller and the topbar decide it from one answer.
 */
class StaticPageController
{
    public function __construct(
        private readonly StaticPageRenderer $renderer,
        private readonly PageAccess $access,
        private readonly ActiveEventContext $context,
        private readonly HubPage $hub,
    ) {}

    public function show(Request $request, string $slug): SymfonyResponse
    {
        /** @var StaticPage $page */
        $page = $this->pages()
            ->where('slug', $slug)
            ->published()
            ->firstOrFail();

        abort_unless($this->access->allows($page, $this->viewerId($request)), 404);

        return $this->renderPage($request, $page);
    }

    /**
     * The `/` landing route. If the current brand (BelongsToBrand's global
     * scope) has a published `home`-slug page this viewer may read, render
     * it through the same block pipeline as `/pages/{slug}`; otherwise fall
     * back to the minimal Welcome page — unless the live hub has taken the
     * root over for this viewer (D-HUB-04).
     */
    public function home(Request $request, OperatorContext $operator): SymfonyResponse|Response
    {
        // The admin host has no brand and therefore no home page: BrandScope
        // hardens the query below to nothing and the operator would land on
        // the empty Welcome page with no way into the console (hotfix
        // 2026-09-13). The console is the only thing this host is for, so
        // `/` goes there; `admin.dashboard` sends a guest on to login itself.
        if ($operator->hasOperator()) {
            return redirect()->route('admin.dashboard');
        }

        // D-HUB-04: for an admitted member whose event's operator turned the
        // switch on, `/` is the hub. A guest never reaches the context call,
        // so the public home page costs what it cost before.
        if ($request->user() !== null) {
            $active = $this->context->current();

            if ($active?->hubReplacesHome === true) {
                return $this->hub->render($request);
            }
        }

        return $this->brandHome($request);
    }

    /** The plain brand home, always — `/home` while the hub occupies `/`. */
    public function plainHome(Request $request, OperatorContext $operator): SymfonyResponse|Response
    {
        if ($operator->hasOperator()) {
            return redirect()->route('admin.dashboard');
        }

        return $this->brandHome($request);
    }

    private function brandHome(Request $request): SymfonyResponse|Response
    {
        $home = $this->pages()
            ->where('slug', 'home')
            ->published()
            ->first();

        if ($home === null || ! $this->access->allows($home, $this->viewerId($request))) {
            return Inertia::render('Welcome');
        }

        return $this->renderPage($request, $home);
    }

    /**
     * A page with a block a guest can post from opts out of the guest page
     * cache (spec 0.24.0 §4b, {@see RendersGuestForm}).
     */
    private function renderPage(Request $request, StaticPage $page): SymfonyResponse
    {
        if ($this->renderer->containsGuestForm($page)) {
            GuestPageCache::doNotCache($request);
        }

        return Inertia::render('StaticPage', [
            'title' => $page->title,
            'blocks' => RenderedBlockData::ofRendered($this->renderer->render($page)),
            'interactions' => $this->interactions($request, $page),
        ])->toResponse($request);
    }

    /**
     * The gallery's interactions block (like, report, comments) for a page
     * whose editors switched the section on, else null (#802, ADR-0076).
     *
     * Everything in it that belongs to a viewer (`hasReacted`, `canReact`,
     * `canReport`, a comment's `isMine`/`canDelete`, a pending comment shown
     * to its author) is built for `$request->user()`. The guest page cache
     * never stores or serves a request with a session or remember cookie
     * (`ServeGuestPageCache`, #764), so a cached answer was built for no
     * viewer and holds none of it; a page that is rendered for a signed-in
     * viewer is also marked not-for-the-cache here, so that stays true should
     * the middleware's rules ever change. A new comment reaches guests when
     * the cached page expires: at most `platform.page_cache.ttl` seconds.
     *
     * @return array<string, mixed>|null
     */
    private function interactions(Request $request, StaticPage $page): ?array
    {
        if (! $page->comments_enabled) {
            return null;
        }

        $viewer = $request->user();

        if ($viewer !== null) {
            GuestPageCache::doNotCache($request);
        }

        $subject = app(Subjects::class)->resolve('platform', 'page', (string) $page->getKey(), $viewer);

        return app(InteractionsReader::class)->summary($subject, $viewer)->toArray();
    }

    /** @return Builder<StaticPage> the public read, as the named public actor (step-5 R53) */
    private function pages(): Builder
    {
        return app(ActionDispatcher::class)->as(Actor::system('platform:public'))->query(PublicStaticPagesQuery::class);
    }

    private function viewerId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return $id === null ? null : (string) $id;
    }
}
