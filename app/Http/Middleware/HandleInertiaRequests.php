<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Observability\CorrelationId;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Konventix\Commerce\Cart\CartSummary;
use Konventix\Compliance\Support\PrivacyPolicyLink;
use Konventix\Identity\Profile\AvatarUrlResolver;
use Konventix\Messaging\Support\SupportAddress;
use Konventix\Platform\Actions\UploadMediaItem;
use Konventix\Platform\Analytics\AnalyticsPage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Blocks\BlockCompositionRenderer;
use Konventix\Platform\Branding\BrandIdentityResolver;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Cookies\CookiePreferences;
use Konventix\Platform\Cookies\CookieRegistry;
use Konventix\Platform\Data\BrandIdentityData;
use Konventix\Platform\Data\BrandMenuEntryData;
use Konventix\Platform\Data\FooterLinkData;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Environment\DeploymentEnvironment;
use Konventix\Platform\Environment\InstanceVersion;
use Konventix\Platform\Hub\ActiveEventContext;
use Konventix\Platform\Locales\LocaleResolver;
use Konventix\Platform\Locales\Locales;
use Konventix\Platform\Models\AdminFavorite;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Navigation\BrandMenu;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Operators\ConsoleEntryLink;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\OperatorDateTimeFormat;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Realtime\OperatorReverbApp;
use Konventix\Platform\Theming\ThemeSelectionResolver;
use ReflectionClass;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $identity = $this->identity();

        return [
            ...parent::share($request),
            // The resolved brand's name on a brand host, the operator's on
            // the admin host — never the deployment's application name,
            // which is nobody's public identity (ADR-0001).
            'name' => $identity->name,
            // Logo and favicon URLs for the shell; every one of them may be
            // null, and the shell falls back to the bundled mark.
            'brand' => $identity,
            // The brand's selectable themes and the signed-in member's stored
            // choice (ADR-0074, D-THM-08). The root template's head script
            // picks the stylesheet from it before first paint; brandTheme.ts
            // follows it on every visit. Null on the admin host: the console
            // keeps its fixed look (D-THM-10).
            // A closure, so a redirect (which renders nothing) asks nothing.
            // Always, so a partial reload (which Inertia merges over the
            // page it restored from history) still carries the fresh value
            // instead of the restored one.
            'themeSelection' => Inertia::always(fn () => app(ThemeSelectionResolver::class)->forRequest(
                $request->user() === null ? null : (string) $request->user()->getAuthIdentifier(),
            )),
            'auth' => [
                // The six-field shape Identity's SPEC promises (ADR-0051 §5):
                // ULID, display name, handle, avatar URL, locale, timezone —
                // never the whole model. The zone is here rather than on each
                // page because it is what every page's timestamps are
                // rendered in (#243), and a page that had to ask for it would
                // be a page that could forget to. The handle since 2026-10-14:
                // the top bar shows `@username`, the public identity
                // (ADR-0065), not the real name.
                'user' => $request->user() === null ? null : [
                    'id' => (string) $request->user()->getAuthIdentifier(),
                    'name' => $request->user()->name,
                    'username' => $request->user()->username,
                    'avatarUrl' => app(AvatarUrlResolver::class)->forUser((string) $request->user()->getAuthIdentifier()),
                    'locale' => $request->user()->locale,
                    'timezone' => $request->user()->timezone,
                ],
            ],
            // #81: whether the signed-in account still owes address
            // confirmation — null for a guest. Deliberately its own top-level
            // prop rather than a sixth field on `auth.user`: Identity's SPEC
            // fixes that shape at five (ULID, display name, avatar URL,
            // locale, timezone) precisely so nothing has to ask "does this
            // belong there" again. `EmailVerificationBanner.vue` is the one
            // consumer — the `verified` route middleware already gates the
            // handful of security-sensitive pages, but everywhere else (the
            // shop, profile settings, a Steam signup's very first page) an
            // unconfirmed address was identifiable and unprompted.
            'emailVerified' => $request->user()?->hasVerifiedEmail(),
            // #529: the address stopped receiving mail. `EmailVerificationBanner.vue`
            // swaps "Resend" (the mail would go to the dead address) for a link
            // to the address form. Null for a guest, like `emailVerified`.
            'emailUndeliverable' => $request->user()?->isEmailUndeliverable(),
            // GitLab #380: the non-blocking "a required text changed" notice,
            // `{titles, url}` while Compliance's login listener has left it
            // on the session, null otherwise. Read by key, never imported
            // (ADR-0004); no query happens here.
            'consentNotice' => $request->hasSession() ? $request->session()->get('compliance.consent_notice') : null,
            // #433: the deployment's VAPID public key, so the push prompt
            // banner (messaging) can offer notifications on any page, not
            // only on the settings page that used to receive it as its own
            // prop. A public key by definition — the browser needs it to
            // subscribe — so sharing it leaks nothing; null (no keys
            // generated) hides every push UI.
            'webPush' => ['publicKey' => config('services.webpush.public_key')],
            // The Reverb application this page talks to (ADR-0025 and its
            // #374 amendment): the brand's on a brand host, the operator
            // console's own on the admin host, which resolves no brand.
            // `resources/js/app.ts` configures Echo from it, because the key
            // differs per host and cannot be a build-time VITE constant.
            'reverb' => $this->reverb(),
            // The brand shell's primary navigation: modules contribute
            // entries from their own providers and the registry filters by
            // module activation and capability at render time (ADR-0003,
            // enforcement point 2). Absent on the admin host, which has its
            // own `admin.navigation`.
            'nav' => app(BrandContext::class)->current() !== null
                ? app(NavigationRegistry::class)
                    ->visible(NavigationItem::AREA_BRAND)
                    ->map(fn (NavigationItem $item): array => $item->toArray())
                    ->all()
                : [],
            // The brand's own entries, rendered after `nav`'s module entries
            // (Task 20): operator-composed rows, resolved for this viewer —
            // a page the viewer may not read is already gone, and so is a
            // parent with nothing left under it. Empty on the admin host,
            // which has no brand and its own chrome.
            'brandMenu' => $this->brandMenu($request),
            // The signed-in account's own entries, rendered in the account
            // menu rather than the topbar. Empty for a guest, so the menu
            // that never renders for one costs no queries either.
            'accountNav' => $request->user() !== null && app(BrandContext::class)->current() !== null
                ? app(NavigationRegistry::class)
                    ->visible(NavigationItem::AREA_ACCOUNT)
                    ->map(fn (NavigationItem $item): array => $item->toArray())
                    ->all()
                : [],
            // #791: where the account menu's "Konsole" entry leads, the
            // console origin for this brand, or null when the signed-in
            // person may not enter it (and for a guest, and off a brand
            // host). `ConsoleScope` decides who may; a closure, so a
            // redirect or a partial reload that does not ask for it costs
            // nothing, and the answer is cached for a minute behind that.
            'consoleUrl' => fn (): ?string => app(ConsoleEntryLink::class)->for(
                $request->user(),
                app(BrandContext::class)->current(),
            ),
            // The event this member is admitted to right now (D-HUB-01, design
            // §5.1): one cache read for a signed-in user, nothing for a guest.
            'activeEvent' => $request->user() !== null && app(BrandContext::class)->current() !== null
                ? app(ActiveEventContext::class)->current()?->toArray()
                : null,
            // Operator console shell data (ADR-0029): only present on the
            // admin host, capability-filtered by the registry. Lazy as a
            // whole: share() runs before the route middleware, and every
            // entry here must read the team id and ConsoleScope that
            // ResolveConsoleScope sets behind `auth` (#163) — a brand user's
            // navigation and capabilities are their brand's, not the
            // operator's.
            'admin' => fn (): ?array => app(OperatorContext::class)->hasOperator() ? [
                'operatorName' => app(OperatorContext::class)->current()?->name,
                // The shell links its logo here. Shared instead of imported from
                // the wayfinder `admin` barrel, which pulls every admin route
                // module into the console's preload closure (#653, AP3).
                'dashboardUrl' => route('admin.dashboard', absolute: false),
                // D-SRC-13, #677: whether the account wants plain-key
                // shortcuts, read off Identity's typed preference by name (the
                // host imports no domain model, ArchitectureTest). An account
                // that never stored a value reads as on.
                'shortcuts' => (bool) data_get($request->user(), 'preferences.consoleShortcuts', true),
                'navigation' => app(NavigationRegistry::class)
                    ->visible(NavigationItem::AREA_ADMIN)
                    ->map(fn (NavigationItem $item): array => $item->toArray())
                    ->all(),
                // In the user's own drag order (ADR-0042), not alphabetical.
                'favorites' => $request->user()
                    ? AdminFavorite::query()
                        ->where('user_id', $request->user()->getKey())
                        ->inUserOrder()
                        ->get(['id', 'label', 'url', 'position'])
                        ->map(fn (AdminFavorite $favorite): array => [
                            'id' => $favorite->getKey(),
                            'label' => $favorite->label,
                            'url' => $favorite->url,
                        ])
                        ->all()
                    : [],
                'selection' => fn (): array => $this->consoleSelection(),
                // Whether the media picker may offer its own upload (#292).
                // The route checks the capability again; this only decides
                // whether the button is drawn.
                // R3/R66: the upload's capability, asked of the actor.
                'canManageMedia' => $request->user() !== null && Actor::fromPrincipal($request->user())->can(UploadMediaItem::capability()),
                // The exact build: version, commit, build date (D-PLT-16,
                // D-PLT-18). The `admin` prop is present on the console's
                // sign-in page too, where the visitor is nobody yet, so this
                // one asks for the console capability itself instead of
                // leaning on the route group.
                'instance' => $request->user() !== null && Actor::fromPrincipal($request->user())->can(Permission::AccessAdmin)
                    ? app(InstanceVersion::class)->details()->toArray()
                    : null,
            ] : null,
            // The operator's footer, rendered by the brand shell on every
            // page (the operator console has its own chrome and renders
            // none of this). The version is not a prop of its own: it is an
            // `instance-version` block in a column (D-PLT-18), rendered
            // Major.Minor-only like every brand-facing surface (D-PLT-16).
            'footer' => [
                'links' => $this->footerLinks(),
                'columns' => $this->footerColumns($request),
                'supportEmail' => $this->supportEmail(),
            ],
            // The corner ribbon a non-production instance wears (GitLab #68):
            // null on production, and the shell renders nothing then. The
            // decision is the server's, never the component's.
            'environment' => app(DeploymentEnvironment::class)->ribbon(),
            // Plausible, per brand (#90, D-ANA-02): the page's masked path and
            // the goals it counts as, or null when analytics is off, on the
            // console and on any host without a brand. Null also keeps the
            // tracker tag out of the document.
            'analytics' => fn (): ?array => app(AnalyticsPage::class)->forRequest($request)?->toArray(),
            // This response's correlation ID (ADR-0056), the same value as
            // its `X-Request-ID` header: what a report from the browser
            // (#88) quotes so that the log lines behind it can be found.
            // Shared rather than rendered into the root template, because
            // an Inertia visit replaces the props and not the document.
            'correlationId' => CorrelationId::current(),
            // How this operator writes a date and a time (#242). Shared
            // rather than per page for the same reason the reader's zone is:
            // `resources/js/lib/datetime.ts` is the only consumer, and a page
            // that had to pass the setting along is a page that could forget.
            'dateTimeFormat' => $this->dateTimeFormat(),
            // ADR-0068: the resolved locale, the chain the catalogs load
            // along (variant → base → fallback), the pickable set for the
            // settings selects, and the brand's own locale for content
            // containers (`lang` on brand text, ADR-0055).
            'locale' => app()->getLocale(),
            'localeChain' => app(Locales::class)->chain(app()->getLocale()),
            'locales' => array_map(
                fn (string $code): array => ['code' => $code, 'name' => app(Locales::class)->nativeName($code)],
                app(Locales::class)->supported(),
            ),
            'contentLocale' => app(BrandContext::class)->current() !== null
                ? app(LocaleResolver::class)->forBrand(app(BrandContext::class)->current())
                : app(LocaleResolver::class)->forOperator(app(OperatorContext::class)->current()),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            // The topbar's cart badge (ADR-0047, Task 11). The query itself
            // lives behind Commerce's own `CartSummary` service — the host
            // layer resolves it by name and never reads a `Cart` row or
            // learns what one is, the same way it already resolves
            // Platform's own registries (`ArchitectureTest`'s dependency
            // check only flags a real type-hinted dependency, never a
            // service resolved through `app()`).
            'cart' => [
                'count' => app(CartSummary::class)->countFor($request),
                // #182: the hold's length, shown before anything is added.
                'holdMinutes' => app(CartSummary::class)->holdMinutes(),
            ],
            // What the visitor decided about storage on their device
            // (slice 21b), and what each module declares it stores — the
            // cookie-settings dialog renders from this and nothing else.
            'cookies' => [
                'functional' => CookiePreferences::fromRequest($request),
                'declared' => app(CookieRegistry::class)->grouped(),
                // Null on the admin host and for a brand with no readable
                // privacy policy: the dialog then shows no link.
                'privacyUrl' => app(PrivacyPolicyLink::class)->forBrand(app(BrandContext::class)->id()),
            ],
        ];
    }

    /**
     * `authEndpoint` is null on a brand host, where Echo keeps its default
     * `/broadcasting/auth`; the console authorises at its own route
     * (`ConsoleBroadcastAuthController`). `app` tells a component which of
     * the two applications the key belongs to — the notification bell only
     * subscribes on a brand's, the operator app having no user channel.
     *
     * @return array{key: string|null, authEndpoint: string|null, app: 'brand'|'operator'}
     */
    private function reverb(): array
    {
        if (app(OperatorContext::class)->hasOperator()) {
            return [
                'key' => OperatorReverbApp::fromConfig(app('config'))?->key,
                'authEndpoint' => route('admin.broadcasting.auth', absolute: false),
                'app' => 'operator',
            ];
        }

        return [
            'key' => app(BrandContext::class)->current()?->reverb_app_key,
            'authEndpoint' => null,
            'app' => 'brand',
        ];
    }

    /**
     * The operator-wide date and time conventions (#242).
     *
     * Resolved through Platform's own service, which finds the operator this
     * request runs as and falls back to the only row there is — so a brand
     * host, where no operator is in context, still renders the conventions of
     * the operator behind it.
     *
     * @return array{date: string, time: string}
     */
    private function dateTimeFormat(): array
    {
        $format = app(OperatorDateTimeFormat::class);

        return [
            'date' => $format->dateFormat()->value,
            'time' => $format->timeFormat()->value,
        ];
    }

    /**
     * The operator's brand/event pick for the console shell (slice 18):
     * the pick itself, the brands to pick from, and the events some module
     * offered for the picked brand.
     *
     * `running` is the console header's live pill (#342): every event in
     * `running` state, across every one of the operator's brands rather than
     * just the picked one — the pill is meant to be seen from any console
     * page, not only while that brand is selected. Asked with `null` for
     * that reason; a contributing source is the one that keeps it inside
     * the operator's own brands (there is no ambient brand to scope it with
     * on the admin host, ADR-0029).
     *
     * @return array{kind: string|null, allBrandsAllowed: bool, brandId: string|null, eventId: string|null, brands: list<array{id: string, name: string}>, events: list<array{id: string, name: string, brandId: string}>, eventsAvailable: bool, running: list<array{id: string, name: string, brandId: string, slug: string, url: string}>, applies: bool}
     */
    private function consoleSelection(): array
    {
        $selection = app(ConsoleSelection::class);
        $sources = app(ConsoleEventSources::class);
        $scope = app(ConsoleScope::class);

        // ResolveConsoleScope runs only behind `auth`; a guest page on the
        // admin host (login) reaches here with the scope untouched.
        if (! $scope->isResolved() && $scope->operatorId() === null && app(OperatorContext::class)->current() !== null) {
            $scope->resolve(app(OperatorContext::class)->current(), null);
        }

        return [
            'kind' => $scope->kind(),
            'allBrandsAllowed' => $scope->allBrandsAllowed(),
            'brandId' => $selection->brandId(),
            'eventId' => $selection->eventId(),
            // The selection bar lists the brands the user may switch to; for a
            // brand user that is wider than the one brand they work in.
            'brands' => $scope->heldBrandOptions(),
            'events' => $sources->hasAny() ? $sources->eventsFor($selection->brandId()) : [],
            'eventsAvailable' => $sources->hasAny(),
            // Each pill carries its own console URL: the header links it without
            // importing the wayfinder `admin/events` module, which drags the
            // route modules of every event sub-area into every console page
            // (#653, AP3).
            'running' => array_map(
                fn (array $event): array => $event + ['url' => route('admin.events.show', $event['id'], absolute: false)],
                $sources->runningFor(null),
            ),
            'applies' => $this->selectionApplies(),
        ];
    }

    /**
     * D-SEL-04: operator-level pages (brands, roles, …) ignore the console
     * selection, so the bar greys out on them.
     */
    private function selectionApplies(): bool
    {
        $controller = request()->route()?->getControllerClass();

        if ($controller === null || ! class_exists($controller)) {
            return true;
        }

        $attributes = (new ReflectionClass($controller))->getAttributes(ConsoleSelectionClass::class);

        return $attributes === [] || $attributes[0]->newInstance()->class !== SelectionClass::OperatorLevel;
    }

    /**
     * The brand's own topbar entries for this viewer (Task 20), through
     * Platform's `BrandMenu` service — the host layer never reads a
     * `BrandMenuItem` row or learns the visibility rule.
     *
     * @return array<int, BrandMenuEntryData>
     */
    private function brandMenu(Request $request): array
    {
        $brand = app(BrandContext::class)->current();

        if ($brand === null) {
            return [];
        }

        $viewerId = $request->user()?->getAuthIdentifier();

        return app(BrandMenu::class)->forViewer($brand, $viewerId === null ? null : (string) $viewerId);
    }

    /**
     * The footer entries of the operator behind the resolved brand: its
     * operator-wide rows plus this brand's own, operator-wide first and each
     * group in its own order.
     *
     * Empty off a brand host: the operator console renders no footer, and
     * asking for one there would be a query for markup nobody emits. Cached
     * per brand and locale in `BrandCache` (0.24.0 §4a); a footer write —
     * operator-wide rows bump every brand of the operator — invalidates it.
     *
     * @return array<int, FooterLinkData>
     */
    private function footerLinks(): array
    {
        $brand = app(BrandContext::class)->current();

        if ($brand === null || $brand->operator_id === null) {
            return [];
        }

        /** @var list<array<string, mixed>> $links */
        $links = app(BrandCache::class)->remember(
            $brand->getKey(),
            'footer-links:'.app()->getLocale(),
            fn (): array => FooterLink::query()
                ->where('operator_id', $brand->operator_id)
                ->where(fn ($query) => $query->whereNull('brand_id')->orWhere('brand_id', $brand->getKey()))
                // Operator-wide rows first, then the brand's own, each in order.
                ->inDisplayOrder()
                ->get()
                ->map(fn (FooterLink $link): array => FooterLinkData::ofModel($link)->toArray())
                ->all(),
        );

        return array_map(fn (array $link): FooterLinkData => FooterLinkData::from($link), $links);
    }

    /**
     * The address participants of the resolved brand write to (#97): shown
     * in the footer, and the same one mail replies go to. Null off a brand
     * host or when neither the brand nor its operator has one. Cached for
     * a minute; saving the brand's mail settings forgets it, an operator
     * contact change is picked up when the minute is over.
     */
    private function supportEmail(): ?string
    {
        $brand = app(BrandContext::class)->current();

        if ($brand === null) {
            return null;
        }

        /** @var array{address: string|null} $cached */
        $cached = app(BrandCache::class)->remember(
            $brand->getKey(),
            'support-email',
            fn (): array => ['address' => app(SupportAddress::class)->forBrand((string) $brand->getKey())],
            60,
        );

        return $cached['address'];
    }

    /**
     * The footer columns of the operator behind the resolved brand: its
     * operator-wide columns plus this brand's own, rendered through the
     * same block pipeline a static page uses.
     *
     * The stored rows are cached per brand (0.24.0 §4a). The rendered blocks
     * are cached on top for every viewer, per locale and URL root, but only
     * the block types that declare themselves viewer-independent
     * (`Blocks\ViewerIndependent`, D-PLT-15); any other type (a gallery the
     * viewer may see) resolves live on each request. A cached
     * block's own data (latest news, a countdown) may lag by up to
     * `platform.page_cache.ttl`, as it would in the guest page cache.
     *
     * @return array<int, array{heading: string|null, blocks: list<array{key: string, component: string, props: array<string, mixed>}>}>
     */
    private function footerColumns(Request $request): array
    {
        $brand = app(BrandContext::class)->current();

        if ($brand === null || $brand->operator_id === null) {
            return [];
        }

        $cache = app(BrandCache::class);
        $renderer = app(BlockCompositionRenderer::class);

        /** @var list<array{heading: string|null, blocks: array<int, array{type?: string, data?: array<string, mixed>}>}> $rows */
        $rows = $cache->remember($brand->getKey(), 'footer-columns', fn (): array => FooterColumn::query()
            ->where('operator_id', $brand->operator_id)
            ->where(fn ($query) => $query->whereNull('brand_id')->orWhere('brand_id', $brand->getKey()))
            ->orderByRaw('brand_id IS NOT NULL')
            ->orderBy('position')
            ->get()
            ->map(fn (FooterColumn $column): array => [
                'heading' => $column->heading,
                'blocks' => $column->blocks?->toArray() ?? [],
            ])
            ->all());

        return array_map(fn (array $row): array => [
            'heading' => $row['heading'],
            'blocks' => $renderer->renderCached($brand->getKey(), $row['blocks'], (int) config('platform.page_cache.ttl', 60)),
        ], $rows);
    }

    /**
     * Whoever this request resolved to. Shared props are built for every
     * response, including ones rendered before ResolveBrand has run, so the
     * unresolved case has to be an answer rather than an exception.
     */
    private function identity(): BrandIdentityData
    {
        $resolver = app(BrandIdentityResolver::class);
        $brand = app(BrandContext::class)->current();

        if ($brand !== null) {
            return $resolver->forBrand($brand);
        }

        $operator = app(OperatorContext::class)->current();

        return $operator !== null
            ? $resolver->forOperator($operator)
            : $resolver->fallback();
    }
}
