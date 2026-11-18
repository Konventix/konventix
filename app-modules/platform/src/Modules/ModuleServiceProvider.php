<?php

declare(strict_types=1);

namespace Konventix\Platform\Modules;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use InterNACHI\Modular\Support\ModuleRegistry;
use Konventix\Platform\Dashboard\AttentionRegistry;
use Konventix\Platform\Dashboard\DashboardCards;
use Konventix\Platform\Http\Middleware\EnsureOperatorHost;
use Konventix\Platform\Http\Middleware\ResolveConsoleScope;
use Konventix\Platform\Http\Middleware\SyncSelectionFromEventRoute;
use Konventix\Platform\Mcp\McpToolRegistry;
use Konventix\Platform\Permissions\DefaultRole;
use Konventix\Platform\Search\SearchRegistry;
use Konventix\Platform\Users\AccountFootprints;

/**
 * Base class every module's ServiceProvider extends.
 *
 * ADR-0003: registration is unconditional and happens at boot. A module always
 * registers its routes, listeners, navigation, Pennant features and
 * GDPR exporters. Whether the module is *active* is a request-time, per-brand
 * Pennant gate applied at four points — routes, navigation, UI slots, listeners.
 *
 * Subclasses override the hooks they need. Nothing here belongs in a central
 * application provider; central module wiring is forbidden.
 *
 * Note on route location: module route files live in `routes/web/`, not
 * `routes/`. InterNACHI/modular auto-`require`s every `routes/*.php` at depth 0
 * with no middleware at all, which would let a route escape both the `web`
 * group and the activation gate. One directory deeper is invisible to that
 * finder, so this provider is the only thing that can register module routes —
 * and it always applies the gate. Enforced by an architecture test.
 */
abstract class ModuleServiceProvider extends ServiceProvider
{
    /**
     * Kernel and Core modules are always on for every brand and carry no
     * `ensure-module` middleware. Pennant-gated modules leave this true.
     */
    protected bool $gateable = true;

    /**
     * The module's Pennant feature name and route-middleware key. Kebab-case,
     * matching the directory under app-modules/.
     */
    abstract public static function moduleName(): string;

    public function register(): void
    {
        $this->registerBindings();
    }

    public function boot(): void
    {
        $this->registerRoutes();
        $this->registerListeners();
        $this->registerNavigation();
        $this->registerMcpTools($this->app->make(McpToolRegistry::class));
        $this->registerHub();
        $this->registerFeatures();
        $this->registerBrandFeatures();
        $this->registerBrandSettingsCards();
        $this->registerCookies();
        $this->registerBlockTypes();
        $this->registerSubjectTypes();
        $this->registerRoomSubjects();
        $this->registerSlots();
        $this->registerDashboardCards($this->app->make(DashboardCards::class));
        $this->registerAttentionProviders($this->app->make(AttentionRegistry::class));
        $this->registerSearchSources($this->app->make(SearchRegistry::class));
        $this->registerAccountFootprints($this->app->make(AccountFootprints::class));
        $this->registerConsoleEventSources();
        $this->registerTargetProviders();
        $this->registerMessageTemplates();
        $this->registerMessageTopics();
        $this->registerNoticeTypes();
        $this->registerSchedule();
        $this->registerGdprExporters();
        $this->registerStorageMigrations();
        $this->registerTranslations();
    }

    /**
     * ADR-0068 §3: a module's catalog travels with the module. Every
     * `lang/<locale>.json` under the module joins the one runtime map.
     */
    protected function registerTranslations(): void
    {
        $lang = $this->modulePath('lang');

        if ($lang !== null && is_dir($lang)) {
            $this->loadJsonTranslationsFrom($lang);
        }
    }

    /**
     * Whether this module can be switched off per brand.
     */
    public function isGateable(): bool
    {
        return $this->gateable;
    }

    /**
     * Default roles this module ships (ADR-0045): starting points an operator
     * gets per brand without assembling capabilities by hand. Materialized
     * by `permissions:sync` and on module activation; a row the operator has
     * edited is never rewritten. Declared beside the module's `Permission`
     * enum and only ever over that enum's cases.
     *
     * @return list<DefaultRole>
     */
    public function defaultRoles(): array
    {
        return [];
    }

    /**
     * The middleware every route in this module runs through.
     *
     * @return array<int, string>
     */
    public function routeMiddleware(): array
    {
        $middleware = ['web'];

        if ($this->gateable) {
            $middleware[] = 'ensure-module:'.static::moduleName();
        }

        return $middleware;
    }

    /**
     * Container bindings owned by this module.
     */
    protected function registerBindings(): void {}

    /**
     * What this module keeps on a storage disk, so `storage:migrate` can move
     * it between disks and repoint the module's own records (ADR-0043).
     * Modules with no stored files implement nothing.
     */
    protected function registerStorageMigrations(): void {}

    /**
     * Scheduled work owned by this module. Deferred through
     * `callAfterResolving` by the implementor so the scheduler is only built
     * in the role that runs it — module wiring never goes into a central
     * kernel (ADR-0003), which is exactly what a central `schedule()` method
     * would become.
     */
    protected function registerSchedule(): void {}

    /**
     * Load every route file in the module's `routes/web/` directory, wrapped in
     * the `web` group and — for gateable modules — the per-brand activation gate.
     *
     * `routes/admin/` files are the module's operator-console surface
     * (ADR-0029): same `web` group, but gated to the operator host and an
     * authenticated operator with the admin capability instead of a brand.
     *
     * `routes/api/` files are the stateless machine surface — see the note in
     * the body. Deliberately not gated per brand: the caller authenticates
     * itself and names its own brand, so there is no ambient one to gate on.
     */
    protected function registerRoutes(): void
    {
        $this->registerRouteDirectory('routes/web', $this->routeMiddleware());

        // `routes/lean/` (0.24.2): brand-resolved, stateless polls — the
        // `lean` group (bootstrap/app.php) instead of `web`, plus the module
        // gate so a switched-off module still 404s.
        $lean = ['lean'];

        if ($this->gateable) {
            $lean[] = 'ensure-module:'.static::moduleName();
        }

        $this->registerRouteDirectory('routes/lean', $lean);

        $this->registerRouteDirectory('routes/admin', [
            'web',
            EnsureOperatorHost::class,
            'auth',
            ResolveConsoleScope::class,
            SyncSelectionFromEventRoute::class,
            'can:platform.access-admin',
        ], prefix: 'admin');

        // `routes/api/` is the stateless machine surface (ADR-0033's entrance
        // API is the first): no session, no CSRF, and no brand resolved from
        // the host — the caller's own credential carries the brand. Each file
        // applies its own authentication, since there is no one scheme every
        // machine caller shares.
        $this->registerRouteDirectory('routes/api', ['api'], prefix: 'api');

        // ADR-0073: the token API. Mounted under /v1 with the `api-v1` group,
        // which Extensibility defines (host → operator → team, token, switch,
        // scope, JSON). Platform names the group only; it never imports
        // Extensibility. `routes/api/*.php` above does not glob into v1/.
        $this->registerRouteDirectory('routes/api/v1', ['api-v1'], prefix: 'v1');
    }

    /**
     * @param  array<int, string>  $middleware
     */
    private function registerRouteDirectory(string $relative, array $middleware, ?string $prefix = null): void
    {
        $directory = $this->modulePath($relative);

        if ($directory === null || ! is_dir($directory)) {
            return;
        }

        $files = glob($directory.'/*.php');

        if ($files === false || $files === []) {
            return;
        }

        sort($files);

        $registrar = Route::middleware($middleware);

        if ($prefix !== null) {
            $registrar = $registrar->prefix($prefix);
        }

        $registrar->group(function () use ($files): void {
            foreach ($files as $file) {
                require $file;
            }
        });
    }

    /**
     * Listeners on other modules' events. Implementations must short-circuit
     * when this module's feature is off for the event's brand context.
     */
    protected function registerListeners(): void {}

    /**
     * Navigation entries contributed to the Platform registry. The registry
     * filters by active feature at render time.
     */
    protected function registerNavigation(): void {}

    /**
     * The tools this module offers the MCP server (D-MCP-05, ADR-0096): one
     * `McpToolSpec` per `/v1` endpoint of the module, registered with
     * Platform's `McpToolRegistry`. Unconditional at boot like navigation;
     * whether anything is reachable is the operator's MCP host and switch.
     * A test compares the registry with the `/v1` route list, so an endpoint
     * added without a tool fails the build.
     */
    protected function registerMcpTools(McpToolRegistry $tools): void {}

    /**
     * Cards and links this module contributes to the live hub (design §5.2,
     * D-HUB-05), registered with Platform's `HubRegistry` — the sibling of
     * `registerNavigation()` above, and unconditional for the same reason:
     * the registry gates by module activation and viewer capability when
     * the hub is rendered, so a module never inspects feature state to
     * decide whether to register (ADR-0003).
     *
     * A card's payload and a link's URL are closures the registry stores
     * and `HubPage` runs per request; the registry is a singleton that
     * outlives a request under Octane, so such a closure resolves its own
     * scoped bindings when it runs and captures none (`.ai/rules/providers.md`).
     */
    protected function registerHub(): void {}

    /**
     * Pennant feature definitions. A gateable module defines its own feature
     * here so the four enforcement points have something to resolve.
     */
    protected function registerFeatures(): void {}

    /**
     * Per-brand features (ADR-0047) this module offers with no module gate
     * behind them — Commerce's `commerce:waiting-room` is the first:
     * Commerce is Core and cannot be switched off, so the waiting room opts
     * in per brand on its own. A module that defines such a feature (`registerFeatures()`) also
     * declares it here with Platform's `BrandFeatureRegistry`, so the brand
     * page's Features card has something to list.
     */
    protected function registerBrandFeatures(): void {}

    /**
     * Settings cards this module adds to the brand edit page with no
     * Pennant feature behind them, declared with Platform's
     * `BrandSettingsCardRegistry` (#434).
     */
    protected function registerBrandSettingsCards(): void {}

    /**
     * Cookies this module sets on the visitor's device, declared for the
     * cookie-settings dialog. A module that sets a cookie and declares
     * nothing is lying to the person about what is on their device.
     */
    protected function registerCookies(): void {}

    /**
     * Static-page block types this module contributes to Platform's block
     * registry. Rendering gates them per brand like UI slots.
     */
    protected function registerBlockTypes(): void {}

    /**
     * Subject types this module offers to Platform's interactions service
     * (ADR-0076): `app(SubjectTypeRegistry::class)->register(new …)`.
     * Unconditional at boot like block types; the registry gates by module
     * activation per brand when a subject is resolved.
     */
    protected function registerSubjectTypes(): void {}

    /**
     * Room subject kinds this module answers for (ADR-0078):
     * `app(RoomSubjectRegistry::class)->register(new …)`. Unconditional at
     * boot; the registry gates by module activation per brand.
     */
    protected function registerRoomSubjects(): void {}

    /**
     * UI slot contributions this module registers with Platform's
     * `SlotRegistry` (ADR-0003 enforcement point 3). Registration is
     * unconditional at boot, same as navigation and block types; the
     * registry gates rendering per module activation when a slot is read.
     *
     * Mirrors `registerBlockTypes()` — modules push their own entries in via
     * `app(SlotRegistry::class)->add(...)`, this base class knows about
     * neither slot names nor contributions.
     */
    protected function registerSlots(): void {}

    /**
     * Cards this module adds to the console dashboard (#503), registered
     * with Platform's `DashboardCards`: `$cards->add(new DashboardCard(…))`.
     * Unconditional at boot like slots; the registry offers a card only
     * when its module is on for a selected brand and its Query is the
     * viewer's to run. The card's endpoint is a `routes/admin/` route named
     * `admin.dashboard.<module>.<card>` that only dispatches that Query.
     */
    protected function registerDashboardCards(DashboardCards $cards): void {}

    /**
     * "Needs attention" providers this module contributes to the console
     * dashboard (#503), registered with Platform's `AttentionRegistry`:
     * `$registry->add(new …)`. Same unconditional pattern; the registry
     * gates on the module and the provider's Query, and guards each
     * provider against failure.
     */
    protected function registerAttentionProviders(AttentionRegistry $registry): void {}

    /**
     * The findable things this module contributes to the console search (#677,
     * ADR-0099), registered with Platform's `SearchRegistry`:
     * `$registry->add(new …)`, one `SearchSource` per kind of row. Same
     * unconditional boot-time pattern; the registry skips a source whose Query
     * the person may not run, narrows the brands by the module's per-brand gate
     * and guards each source against failure.
     */
    protected function registerSearchSources(SearchRegistry $registry): void {}

    /**
     * The counted lines this module adds to the console's account page (#800),
     * registered with Platform's `AccountFootprints`: `$registry->add(new …)`,
     * one `AccountFootprintSource` per kind of record a person owns. Same
     * unconditional boot-time pattern; the registry narrows the brands by the
     * module's per-brand gate and guards each source against failure.
     */
    protected function registerAccountFootprints(AccountFootprints $registry): void {}

    /**
     * Options for the console's event selector — see
     * `Operators\ConsoleEventSources`. Same unconditional boot-time pattern
     * as `registerSlots()`: the module that owns events contributes them,
     * because Platform owns the selector but may not read Event's tables.
     */
    protected function registerConsoleEventSources(): void {}

    /**
     * Options and labels for the console's binding-target pickers — see
     * `Targets\TargetDirectory` (ADR-0066, D-CPL-11). Same unconditional
     * boot-time pattern as `registerSlots()`: the module that owns a kind
     * contributes it, because Platform owns the registry but may read no
     * other module's tables.
     */
    protected function registerTargetProviders(): void {}

    /**
     * Per-module GDPR export/anonymization handlers, registered with Compliance.
     */
    /**
     * Message templates this module registers with Messaging's
     * TemplateRegistry (same unconditional boot-time pattern as
     * registerBlockTypes/registerSlots).
     */
    protected function registerMessageTemplates(): void {}

    /**
     * Notification topics this module declares with Messaging's
     * TopicRegistry (ADR-0041) — the unit of preference and delivery
     * policy, declared next to the templates that use it.
     */
    protected function registerMessageTopics(): void {}

    /**
     * Orga notice types and their subjects this module declares with
     * Messaging's `NoticeTypeRegistry` (#649 AP3, D-NTF-02): the type, its
     * default chain and delivery, and the `NoticeSubject` that answers who
     * may see a subject and whether it has a reaction of its own. Called
     * after the templates and topics the types name are registered.
     */
    protected function registerNoticeTypes(): void {}

    protected function registerGdprExporters(): void {}

    /**
     * Absolute path to a file inside this module, or null when the module is
     * not registered with the modular registry.
     */
    protected function modulePath(string $relative = ''): ?string
    {
        $module = $this->app->make(ModuleRegistry::class)->module(static::moduleName());

        return $module?->path($relative);
    }
}
