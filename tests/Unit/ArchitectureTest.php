<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| Module boundary enforcement
|--------------------------------------------------------------------------
|
| Scope (#321, operator decision 2026-11-02): these import guards judge
| `src/` and the other non-test module code. Tests are exempt BY DESIGN —
| every module's `tests` directory and the root `tests` directory — because integration tests
| build state through other modules' factories, models and enums. The module
| of a file comes from its path, never from a declared namespace (Pest test
| files declare none, which is how the guard once went blind); a dedicated test
| below fails if any `src/` file is not scanned or not attributed to its module.
|
| ADR-0004 requires the build to fail on cross-module model imports. LanCore's
| DDD boundaries existed on paper only — Competition imported 25 foreign models,
| Shop 24, Event 21 — because nothing checked. This is the check.
|
| The rule: a module may reach into another module's `Events\` namespace (events
| are the public contract) and into `Konventix\Platform\` (the kernel every
| module is built on). Everything else across a module boundary is a violation.
|
*/

/**
 * Project root. Unit tests do not boot the framework, so `base_path()` is not
 * available here — and an architecture test should not need a booted app.
 */
function projectPath(string $to = ''): string
{
    return rtrim(dirname(__DIR__, 2).'/'.$to, '/');
}

/**
 * Every non-test PHP file under app-modules/, with its path-derived module and imports.
 *
 * @return array<int, array{path: string, module: string, imports: array<int, string>}>
 */
function moduleSourceFiles(): array
{
    static $files = null;

    if ($files !== null) {
        return $files;
    }

    $finder = Finder::create()
        ->files()
        ->in(projectPath('app-modules'))
        ->name('*.php');

    $files = [];

    foreach ($finder as $file) {
        $contents = $file->getContents();

        $path = str_replace(projectPath().'/', '', $file->getRealPath());

        // Explicit, deliberate exemption (#321, operator decision 2026-11-02):
        // integration tests may import other modules' factories, models and
        // enums to build state. This is a rule, not a blind spot.
        if (str_contains($path, '/tests/')) {
            continue;
        }

        // The owning module comes from the PATH (`app-modules/<module>/...`),
        // not from a declared namespace, which not every file has (#321).
        $directory = explode('/', $path)[1];
        $module = str_replace(' ', '', ucwords(str_replace('-', ' ', $directory)));

        preg_match_all('/^use\s+(Konventix\\\\[^;\s]+)/m', $contents, $uses);

        $files[] = [
            'path' => $path,
            'module' => $module,
            'imports' => $uses[1],
        ];
    }

    return $files;
}

it('never imports another module internals across a boundary', function (): void {
    $violations = [];

    foreach (moduleSourceFiles() as $file) {
        foreach ($file['imports'] as $import) {
            $segments = explode('\\', $import);
            $importedModule = $segments[1] ?? null;

            // Same module, or the Platform kernel every module builds on.
            if ($importedModule === $file['module'] || $importedModule === 'Platform') {
                continue;
            }

            // Events are the public contract between modules (ADR-0004).
            if (($segments[2] ?? null) === 'Events') {
                continue;
            }

            // Messaging's declared send API (its SPEC: "The send API modules
            // consume is SendMessage::handle(SendMessageRequest)", in
            // `Sending\` since 0.27.0, ADR-0015 step 1 R2; `Actions\` stays
            // allow-listed for the console Actions tests import) — the
            // kernel-tier service every module addresses messages through,
            // plus the template registration surface, plus the topic
            // registration surface (`Topics\Topic`/`TopicRegistry`,
            // `ModuleServiceProvider::registerMessageTopics()`'s own hook —
            // ADR-0048 point 3 is the first module besides Messaging to use
            // it) and the `Channel` enum a topic declaration needs to name
            // its default channels, and `Contracts\BrandAudience`,
            // `Contracts\RegisteredAudience`, `Contracts\AdmittedAudience`,
            // the consumer-owned audience contracts Identity, Registration
            // and Admission bind (#354, #102), and the notice chain surface
            // (`Notices\NoticeType`/`NoticeTypeRegistry`/`RaiseNotice` and
            // their values, `Contracts\NoticeSubject`/`NoticeSummary`/
            // `OnCallRoster`, #649 AP3, D-NTF-02). Models stay forbidden: no
            // module may touch Messaging's log/settings tables.
            if ($importedModule === 'Messaging' && in_array($segments[2] ?? null, ['Actions', 'Sending', 'Data', 'Templates', 'Topics', 'Enums', 'Contracts', 'Notices'], true)) {
                continue;
            }

            // Compliance's GDPR and audit contract surfaces: both are
            // published FOR other modules. `Gdpr\GdprHandler` is implemented
            // and registered via registerGdprExporters() (ADR-0003);
            // `Audit\AuditableEvent` is implemented by a module's own event
            // so Compliance's wildcard subscriber records it (Round 6
            // D-BATCH), and `Audit\AuditRecorder` is what a module calls for
            // an action with no event to subscribe to. `Retention\
            // RetentionCategoryRegistry` is where a module declares the
            // retention category it discharges, next to its own listener
            // (#698). Compliance's models stay forbidden.
            if ($importedModule === 'Compliance' && in_array($segments[2] ?? null, ['Gdpr', 'Audit', 'Enums', 'Retention'], true)) {
                continue;
            }

            $violations[] = "{$file['path']} imports {$import}";
        }
    }

    expect($violations)->toBe([], implode("\n", [
        'Cross-module import detected. Modules talk through events only (ADR-0004).',
        'Reference foreign entities by ULID; if you need foreign display data,',
        'maintain a read model in your own module fed by the owner\'s events.',
        '',
        ...$violations,
    ]));
});

it('never imports another module Eloquent model, not even from Platform kernel code', function (): void {
    $violations = [];

    foreach (moduleSourceFiles() as $file) {
        foreach ($file['imports'] as $import) {
            $segments = explode('\\', $import);

            if (($segments[1] ?? null) === $file['module']) {
                continue;
            }

            // Platform's Brand is the scoping primitive and Role/Permission are
            // the authorization primitives; those are infrastructure, not domain
            // data. Models\Concerns\* holds the traits (BelongsToBrand) every
            // brand-owned model MUST use (ADR-0010) — mechanism, not data.
            // Any *other* foreign model is a boundary violation.
            $isPlatformPrimitive = ($segments[1] ?? null) === 'Platform'
                && (
                    in_array($import, [
                        'Konventix\Platform\Models\Brand',
                        'Konventix\Platform\Models\Role',
                        'Konventix\Platform\Models\Permission',
                        'Konventix\Platform\Models\Operator',
                    ], true)
                    || str_starts_with($import, 'Konventix\Platform\Models\Concerns\\')
                    || str_starts_with($import, 'Konventix\Platform\Models\Scopes\\')
                );

            if (($segments[2] ?? null) === 'Models' && ! $isPlatformPrimitive) {
                $violations[] = "{$file['path']} imports the foreign model {$import}";
            }
        }
    }

    expect($violations)->toBe([], implode("\n", [
        'A module imported another module\'s Eloquent model (ADR-0004).',
        '',
        ...$violations,
    ]));
});

it('scans every src file and attributes it to the module its path says (#321)', function (): void {
    $scanned = [];

    foreach (moduleSourceFiles() as $file) {
        $scanned[$file['path']] = $file['module'];
    }

    $unscanned = [];
    $misattributed = [];
    $count = 0;

    foreach (Finder::create()->files()->in(glob(projectPath('app-modules/*/src')) ?: [])->name('*.php') as $src) {
        $count++;
        $path = str_replace(projectPath().'/', '', $src->getRealPath());

        if (! isset($scanned[$path])) {
            $unscanned[] = $path;

            continue;
        }

        // A declared namespace, where present, must agree with the path.
        if (preg_match('/^namespace\s+Konventix\\\\([^\\\\;]+)/m', $src->getContents(), $namespace) === 1 && $namespace[1] !== $scanned[$path]) {
            $misattributed[] = "{$path}: path says {$scanned[$path]}, namespace says {$namespace[1]}";
        }
    }

    expect($unscanned)->toBe([], 'A src file the boundary guards never read.')
        ->and($misattributed)->toBe([])
        ->and($count)->toBeGreaterThan(900);
});

it('never reads another module\'s table by name (ADR-0004, #725)', function (): void {
    // The import guards above see `use` lines; a raw `DB::table('x')` imports
    // nothing. Table ownership comes from the migrations: the module whose
    // migrations `Schema::create()` a table owns it. Tables nobody creates in
    // app-modules/ (spatie's roles and model_has_roles) and Platform's tables
    // (the kernel, `external_references` among them) are shared by design.
    $owners = [];
    $reads = [];

    foreach (phpSources('app-modules') as $path => $contents) {
        $module = explode('/', $path)[1];

        if (str_contains($path, '/database/migrations/')) {
            if (preg_match_all('/Schema::create\(\s*\'([a-z0-9_]+)\'/', $contents, $created) > 0) {
                foreach ($created[1] as $table) {
                    $owners[$table] = $module;
                }
            }

            continue;
        }

        if (str_contains($path, '/tests/') || ! str_contains($path, '/src/')) {
            continue;
        }

        $found = preg_match_all('/(?:DB::table|->from|->join|->leftJoin|->rightJoin)\(\s*\'([a-z0-9_]+)(?: as \w+)?\'/', $contents, $tables);

        if ($found > 0) {
            foreach (array_unique($tables[1]) as $table) {
                $reads[] = [$path, $module, $table];
            }
        }
    }

    // Today's cases, named so a new one fails. Each should move onto a
    // contract or a read model; none is a reason to add a second.
    $known = [
        // Issuer's display name from Identity's `users`; wants an Identity contract.
        'app-modules/extensibility/src/Data/ApiTokenRowData.php|users',
    ];

    $violations = [];
    $seen = [];

    foreach ($reads as [$path, $module, $table]) {
        $owner = $owners[$table] ?? null;

        if ($owner === null || $owner === $module || $owner === 'platform') {
            continue;
        }

        $key = "{$path}|{$table}";

        if (in_array($key, $known, true)) {
            $seen[] = $key;

            continue;
        }

        $violations[] = "{$path} reads {$table}, owned by {$owner}";
    }

    expect($violations)->toBe([], implode("\n", [
        'A module read another module\'s table by name (ADR-0004). Use an event, a contract or a read model.',
        '',
        ...$violations,
    ]))->and($seen)->toBe($known, 'A known cross-module table read is gone: remove it from the allow-list.')
        ->and(count($owners))->toBeGreaterThan(200);
});

/*
|--------------------------------------------------------------------------
| Module registration conventions
|--------------------------------------------------------------------------
*/

it('registers every module through a provider extending ModuleServiceProvider', function (): void {
    $providers = Finder::create()
        ->files()
        ->in(projectPath('app-modules'))
        ->path('src/Providers')
        ->name('*ServiceProvider.php');

    expect(iterator_count($providers))->toBe(21);

    $offenders = [];

    foreach ($providers as $provider) {
        if (! str_contains($provider->getContents(), 'extends ModuleServiceProvider')) {
            $offenders[] = $provider->getFilename();
        }
    }

    expect($offenders)->toBe(
        [],
        'Every module provider must extend ModuleServiceProvider so routes, policies, '
        .'listeners, navigation, features and GDPR exporters register the same way (ADR-0003).'
    );
});

it('keeps module route files out of the directory modular auto-requires', function (): void {
    // InterNACHI/modular requires every `routes/*.php` at depth 0 with NO
    // middleware — a route there would escape both `web` and the activation
    // gate. Module routes belong in `routes/web/`, loaded by the provider.
    $stray = glob(projectPath('app-modules/*/routes/*.php')) ?: [];

    expect(array_map(fn (string $p): string => str_replace(projectPath().'/', '', $p), $stray))
        ->toBe([], 'Move these into routes/web/ so ModuleServiceProvider applies the module gate.');
});

it('never lists a module provider in the central bootstrap file', function (): void {
    // ADR-0003: modules self-register. LanCore's 408-line central provider
    // wiring every domain is the anti-example.
    expect(file_get_contents(projectPath('bootstrap/providers.php')))
        ->not->toContain('Konventix\\');
});

/*
|--------------------------------------------------------------------------
| Language-level conventions
|--------------------------------------------------------------------------
|
| These three were `arch()` chains until the branch review, and all three
| evaluated nothing. Modules are path repositories, so `autoload_psr4.php`
| carries `Konventix\Platform\`, `Konventix\Commerce\` and seventeen more
| but no bare `Konventix\`; pest-arch resolves a layer by asking whether the
| *prefix* starts with the expectation, gets an empty directory list, and
| iterates it. `toUseStrictTypes()` then made 0 assertions, and the two
| `->not->` chains had their empty-count failure swallowed by the lazy
| expectation they never verified. The proof was `expect('App')->not->
| toUse('Konventix')` sitting green while `HandleInertiaRequests` imported
| twenty Konventix classes.
|
| So they iterate real files now, through the same `Finder` the two guards
| above use, and the third one says what is actually true rather than what
| read well.
|
*/

/**
 * Every hand-written PHP file the modules and the host ship.
 *
 * Blade templates are excluded: they are markup, and `declare(strict_types=1)`
 * in one would be a syntax error in the middle of a document.
 *
 * @return array<string, string> relative path => contents
 */
function phpSources(string ...$roots): array
{
    $finder = Finder::create()
        ->files()
        ->in(array_map(projectPath(...), $roots))
        ->name('*.php')
        ->notName('*.blade.php');

    $sources = [];

    foreach ($finder as $file) {
        $sources[str_replace(projectPath().'/', '', $file->getRealPath())] = $file->getContents();
    }

    return $sources;
}

it('declares strict types in every module and host file', function (): void {
    $offenders = [];

    foreach (phpSources('app-modules', 'app') as $path => $contents) {
        if (! str_contains($contents, 'declare(strict_types=1);')) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([])
        // A guard that silently iterates nothing passes forever — which is
        // exactly what the `arch()` chain this replaced did.
        ->and(count(phpSources('app-modules', 'app')))->toBeGreaterThan(900);
});

it('never lets a module depend on the host application layer', function (): void {
    // The direction is one-way by construction (ADR-0003): the host wires
    // modules, modules know nothing about the host. An `App\` import inside
    // `app-modules/` would make a module unusable in any other application,
    // which is the whole point of them being packages.
    $offenders = [];

    foreach (phpSources('app-modules') as $path => $contents) {
        preg_match_all('/^use\s+(App\\\\[^;\s]+)/m', $contents, $uses);

        foreach ($uses[1] as $import) {
            $offenders[] = $path.' → '.$import;
        }
    }

    expect($offenders)->toBe([]);
});

it('keeps console controllers off Brand::query() — the console scope decides which brands exist', function (): void {
    // #163: a brand picker or name map built from every brand leaks the
    // operator's other brands to a brand user. `ConsoleScope` is the one
    // source; the brands list reads through `BrandsQuery` since step 5, so
    // there is no exception. Any static `Brand::` call counts (Task 6c), not
    // just the query starters.
    $offenders = [];

    foreach (phpSources('app-modules') as $path => $contents) {
        if (! str_contains($path, '/Http/Controllers/Admin/')) {
            continue;
        }

        if (preg_match('/\bBrand::(?!class\b)\w+\(/', $contents) === 1) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

it('keeps a domain module’s models out of the host’s request path', function (): void {
    // The honest form of "models are never touched from the host application
    // layer", which was never true: `HandleInertiaRequests` reads `Brand`,
    // `FooterLink` and `AdminFavorite`, and the install and demo-seed commands
    // create half the schema.
    //
    // What holds is narrower and worth keeping: Platform is the kernel every
    // module is built on and the host may reach its models directly; a
    // *domain* module's models belong to that module, and the host reaches
    // them only from a provisioning command — where the alternative is a
    // module-owned installer the modules do not have.
    $allowed = [
        // A gate closure has to name the type it is handed, and the
        // authenticated user is Identity's model whatever the gate is for.
        'app/Providers/ObservabilityServiceProvider.php → Konventix\Identity\Models\User',
    ];

    $offenders = [];

    foreach (phpSources('app') as $path => $contents) {
        if (str_starts_with($path, 'app/Console/Commands/')) {
            continue;
        }

        preg_match_all('/^use\s+(Konventix\\\\([^\\\\]+)\\\\Models\\\\[^;\s]+)/m', $contents, $uses, PREG_SET_ORDER);

        foreach ($uses as $use) {
            if ($use[2] === 'Platform') {
                continue;
            }

            $entry = $path.' → '.$use[1];

            if (! in_array($entry, $allowed, true)) {
                $offenders[] = $entry;
            }
        }
    }

    expect($offenders)->toBe([]);
});

/**
 * Every class implementing Platform's AuthorizingAction, by fully-qualified
 * name. Resolved from source text, not reflection, so the test needs no
 * booted application.
 *
 * @return list<string>
 */
function authorizingActionClasses(): array
{
    $classes = [];

    foreach (phpSources('app-modules') as $source) {
        if (! str_contains($source, 'AuthorizingAction') || ! preg_match('/^namespace\s+([^;]+);/m', $source, $ns)) {
            continue;
        }

        if (preg_match('/^(?:final\s+|readonly\s+)*class\s+(\w+)[^{]*implements[^{]*\bAuthorizingAction\b/m', $source, $class)) {
            $classes[] = $ns[1].'\\'.$class[1];
        }
    }

    return $classes;
}

/**
 * The dispatcher rule (ADR-0015): a file outside src/Actions/, the tests and
 * the dispatcher itself that imports an authorizing Action may name the class
 * (for dispatch/can), but must never resolve and call it itself —
 * `app(X::class)`, `new X`, or a typed `X $x` parameter or property.
 *
 * Every file is read once and indexed by the `use <name>;` substrings it
 * holds, overlapping ones included (the lookahead) — exactly what the former
 * per-Action `str_contains($source, 'use '.$fqcn.';')` probe matched, since a
 * class name holds no `;`. That probe re-read all of app-modules/ and app/
 * from disk once per Action: 485 × 5,275 files, 36-42 s locally and 420-470 s
 * on a busy CI runner, the floor of every test shard (#585).
 *
 * @param  array<string, string>  $sources  relative path => contents
 * @param  list<string>  $actions  fully-qualified AuthorizingAction classes
 * @return array{violations: list<string>, importers: int}
 */
function authorizationDirectCallViolations(array $sources, array $actions): array
{
    $wanted = array_flip($actions);
    $importers = [];

    foreach ($sources as $path => $source) {
        if (str_contains($path, '/tests/') || str_contains($path, '/src/Actions/') || str_ends_with($path, 'ActionDispatcher.php')) {
            continue;
        }

        preg_match_all('/(?=use ([^;]*);)/', $source, $uses);

        foreach (array_unique($uses[1]) as $imported) {
            if (isset($wanted[$imported])) {
                $importers[$imported][] = $path;
            }
        }
    }

    $violations = [];
    $inspected = 0;

    foreach ($actions as $fqcn) {
        $name = substr($fqcn, strrpos($fqcn, '\\') + 1);

        foreach ($importers[$fqcn] ?? [] as $path) {
            $inspected++;

            if (preg_match('/app\(\s*'.$name.'::class\s*\)|new\s+'.$name.'\b|'.$name.'\s+\$\w+\s*[,)]/', $sources[$path])) {
                $violations[] = "{$path} resolves {$name} itself instead of dispatching it";
            }
        }
    }

    return ['violations' => $violations, 'importers' => $inspected];
}

it('calls an authorizing action only through the dispatcher or from another action', function (): void {
    $result = authorizationDirectCallViolations(phpSources('app-modules', 'app'), authorizingActionClasses());

    // A guard that iterates nothing passes forever: 615 files outside
    // src/Actions/ import an authorizing Action today (0.34.0).
    expect($result['importers'])->toBeGreaterThanOrEqual(550)
        ->and($result['violations'])->toBe([], implode("\n", ['Dispatch authorizing actions through ActionDispatcher (ADR-0015).', ...$result['violations']]));
});

it('authorization guard: the dispatcher rule fails on a planted service that resolves an authorizing Action itself', function (): void {
    $actions = ['Konventix\Sponsoring\Actions\SyncCompetitionSponsors'];

    expect(authorizationDirectCallViolations(authorizationFixture('Services/PlantedActionCaller.php.stub'), $actions)['violations'])
        ->toBe(['tests/Fixtures/AuthorizationGuard/Services/PlantedActionCaller.php.stub resolves SyncCompetitionSponsors itself instead of dispatching it']);
});

it('authorization guard: the dispatcher rule catches every way of resolving an Action', function (string $resolution): void {
    $source = "<?php\nuse Konventix\\Sponsoring\\Actions\\SyncCompetitionSponsors;\nfinal class Bad\n{\n    {$resolution}\n}\n";

    expect(authorizationDirectCallViolations(['app-modules/x/src/Services/Bad.php' => $source], ['Konventix\Sponsoring\Actions\SyncCompetitionSponsors'])['violations'])
        ->toBe(['app-modules/x/src/Services/Bad.php resolves SyncCompetitionSponsors itself instead of dispatching it']);
})->with([
    'app(X::class)' => 'public function a(): void { app( SyncCompetitionSponsors::class )->handle(); }',
    'new X' => 'public function a(): void { (new SyncCompetitionSponsors)->handle(); }',
    'typed parameter' => 'public function a(SyncCompetitionSponsors $sync, int $b): void {}',
    'promoted property' => 'public function __construct(private readonly SyncCompetitionSponsors $sync) {}',
]);

it('authorization guard: the dispatcher rule lets Actions, tests, the dispatcher and dispatching callers name an Action', function (): void {
    $actions = ['Konventix\Sponsoring\Actions\SyncCompetitionSponsors'];
    $resolves = "<?php\nuse Konventix\\Sponsoring\\Actions\\SyncCompetitionSponsors;\nfinal class Inner\n{\n    public function __construct(private readonly SyncCompetitionSponsors \$sync) {}\n}\n";

    $result = authorizationDirectCallViolations([
        // Exempt by path: an Action composing another, a test, the dispatcher.
        'app-modules/x/src/Actions/Compose.php' => $resolves,
        'app-modules/x/tests/ComposeTest.php' => $resolves,
        'app-modules/platform/src/Authorization/ActionDispatcher.php' => $resolves,
        // Imports the Action and only names it for the dispatcher.
        'app-modules/x/src/Listeners/Dispatches.php' => "<?php\nuse Konventix\\Sponsoring\\Actions\\SyncCompetitionSponsors;\nfinal class Dispatches\n{\n    public function handle(object \$event): void\n    {\n        \$this->dispatcher->as(Actor::system('x:y'))->dispatch(SyncCompetitionSponsors::class, \$event->summary, []);\n    }\n}\n",
        // Resolves a class of the same short name that is not the Action.
        'app-modules/x/src/Services/SameName.php' => "<?php\nuse Konventix\\X\\Support\\SyncCompetitionSponsors;\nfinal class SameName\n{\n    public function __construct(private readonly SyncCompetitionSponsors \$sync) {}\n}\n",
    ], $actions);

    expect($result['violations'])->toBe([])
        ->and($result['importers'])->toBe(1);
});

it('keeps /v1 controllers on the dispatcher', function (): void {
    $violations = [];
    $inspected = 0;

    // The controllers mounted under /v1 are exactly those the v1 route files
    // import: resolve each `use ...\Http\Controllers\...;` to its source file.
    foreach (glob(projectPath('app-modules/*/routes/api/v1/*.php')) ?: [] as $routeFile) {
        preg_match_all('/^use\s+Konventix\\\\\w+\\\\(Http\\\\Controllers\\\\[\w\\\\]+);/m', (string) file_get_contents($routeFile), $matches);

        foreach ($matches[1] as $class) {
            $relative = str_replace('\\', '/', $class).'.php';

            foreach (glob(projectPath("app-modules/*/src/{$relative}")) ?: [] as $path) {
                $source = (string) file_get_contents($path);
                $inspected++;

                foreach (['Gate::authorize', '->authorize(', '->handle('] as $needle) {
                    if (str_contains($source, $needle)) {
                        $violations[] = "{$path} uses {$needle}";
                    }
                }
            }
        }
    }

    // A style change to the route files must not turn this rule into a no-op.
    expect($inspected)->toBeGreaterThan(0)
        ->and($violations)->toBe([]);
});

/**
 * #383: a /v1 controller's every public method goes through the dispatcher
 * (ADR-0015), not merely "does not call Gate". A method with no
 * `ActionDispatcher` in its signature or body is a way to answer a request
 * with no capability check at all, so each one must be named in $allowed as
 * `Controller::method`, with the reason beside it.
 *
 * @param  array<string, string>  $sources  path => contents
 * @param  list<string>  $allowed
 * @return list<string>
 */
function v1ControllerDispatcherViolations(array $sources, array $allowed): array
{
    $violations = [];

    foreach ($sources as $path => $source) {
        $code = authorizationCode($source);
        $class = basename($path, '.php');

        preg_match_all('/public\s+(?:static\s+)?function\s+(\w+)\s*\(/', $code, $methods, PREG_OFFSET_CAPTURE);

        foreach ($methods[1] as [$name, $offset]) {
            if ($name === '__construct' || in_array("{$class}::{$name}", $allowed, true)) {
                continue;
            }

            $open = strpos($code, '{', $offset);
            $end = $open;

            for ($depth = 0, $i = (int) $open; $i < strlen($code); $i++) {
                $depth += match ($code[$i]) {
                    '{' => 1,
                    '}' => -1,
                    default => 0,
                };

                if ($depth === 0) {
                    $end = $i;

                    break;
                }
            }

            if (! str_contains(substr($code, $offset, $end - $offset + 1), 'ActionDispatcher')) {
                $violations[] = "{$path}: {$class}::{$name}() never uses the ActionDispatcher";
            }
        }
    }

    return $violations;
}

it('sends every public /v1 controller method through the ActionDispatcher', function (): void {
    $sources = [];

    foreach (glob(projectPath('app-modules/*/routes/api/v1/*.php')) ?: [] as $routeFile) {
        preg_match_all('/^use\s+Konventix\\\\\w+\\\\(Http\\\\Controllers\\\\[\w\\\\]+);/m', (string) file_get_contents($routeFile), $matches);

        foreach ($matches[1] as $class) {
            foreach (glob(projectPath('app-modules/*/src/'.str_replace('\\', '/', $class).'.php')) ?: [] as $path) {
                $sources[$path] = (string) file_get_contents($path);
            }
        }
    }

    // /v1/me and the OpenAPI document read no module data: the token's own identity and a static document.
    $allowed = ['MeController::__invoke', 'OpenApiController::__invoke'];

    expect($sources)->not->toBe([])
        ->and(v1ControllerDispatcherViolations($sources, $allowed))->toBe([]);
});

it('flags a /v1 controller method that answers without the dispatcher', function (): void {
    $planted = <<<'PHP'
        <?php
        final class Sneaky
        {
            public function __construct(private readonly Thing $thing) {}

            public function fine(Request $r, ActionDispatcher $dispatcher): array { return $dispatcher->query(X::class)->get(); }

            public function leaks(Request $r): array { return Order::query()->get(); }

            // $dispatcher is only mentioned here
            public function sneaky(): void { if (true) { return; } }
        }
        PHP;

    expect(v1ControllerDispatcherViolations(['app-modules/x/src/Http/Controllers/Sneaky.php' => $planted], []))
        ->toHaveCount(2)
        ->and(v1ControllerDispatcherViolations(['app-modules/x/src/Http/Controllers/Sneaky.php' => $planted], ['Sneaky::leaks', 'Sneaky::sneaky']))->toBe([]);
});

/*
|--------------------------------------------------------------------------
| ADR-0015 everywhere: the authorization guard
|--------------------------------------------------------------------------
|
| Umbrella spec 2026-10-18 §5. Since 0.32.0 the guard covers every directory
| under app-modules/ and the host's app/, with no list (step-5 R67); the
| per-module AuthorizationArchitectureTest copies are folded in.
| The rules read source text (no booted app) and pin `app-modules/<m>/src`:
|
|  1. every file in src/Actions (except Concerns/) is a final AuthorizingAction;
|     every file in src/Queries is a Query;
|  2. no controller (webhooks and Api/ included; app/Http/Controllers too) uses
|     Gate::, ->authorize(, ->handle(, or reaches a module's model statically
|     (`Model::`, `new Model`) — naming a model as a type is allowed (#507);
|  3. no Job, Listener or Console class runs an authorizing Action with
|     ->handle() — they dispatch as a named system actor (projection and merge
|     listeners write their own tables and call no Action, so they are not
|     affected);
|  4. nothing imports the Gate facade or contract, registers a policy, or asks
|     a user ->can( / ->cannot( / ->hasPermissionTo( — except the files in
|     authorizationGateAllowlist();
|  5. NavigationItem, HubCard and HubLink declare no permission (an entry is
|     shown by the Query of its page);
|  6. a module's system actors are named '<module>:<what>'.
|
| The rules are pure functions over `path => contents`, so the planted
| fixtures under tests/Fixtures/AuthorizationGuard prove each one fails.
*/

/**
 * Every module (umbrella §5 since 0.32.0): no list to keep — a module is
 * covered the moment its directory exists.
 *
 * @return list<string>
 */
function authorizationModules(): array
{
    $modules = array_map(basename(...), glob(projectPath('app-modules/*'), GLOB_ONLYDIR) ?: []);
    sort($modules);

    return $modules;
}

/**
 * Every PHP file below `app/<relative>`, recursive — the host's share of the
 * guard (rules 2–4).
 *
 * @return array<string, string> relative path => contents
 */
function authorizationHostSources(string $relative): array
{
    $path = projectPath("app/{$relative}");

    if (! is_dir($path)) {
        return [];
    }

    $files = [];

    foreach (Finder::create()->files()->in($path)->name('*.php') as $file) {
        $files[str_replace(projectPath().'/', '', (string) $file->getRealPath())] = $file->getContents();
    }

    ksort($files);

    return $files;
}

/**
 * Rule 5: the navigation and hub entries carry no permission string — an
 * entry is shown by the Query of its page (umbrella §4.3).
 *
 * @param  array<string, string>  $sources
 * @return list<string>
 */
function authorizationNavigationViolations(array $sources): array
{
    $violations = [];

    foreach ($sources as $path => $source) {
        if (preg_match('/\$permission\b/', authorizationCode($source)) === 1) {
            $violations[] = "{$path} declares a permission on a navigation or hub entry";
        }
    }

    return $violations;
}

/**
 * Rule 6: a module's system actors are named `<module>:<what>` — a literal
 * `Actor::system('…')` or an `ACTOR = '…'` constant.
 *
 * @param  array<string, string>  $sources
 * @return list<string>
 */
function authorizationActorNameViolations(string $module, array $sources): array
{
    $violations = [];

    foreach ($sources as $path => $source) {
        preg_match_all("/Actor::system\(\s*'([^']*)'|\bACTOR\s*=\s*'([^']*)'/", authorizationCode($source), $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $name = ($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? '');

            if (preg_match('/^'.preg_quote($module, '/').':[a-z0-9-]+$/', $name) !== 1) {
                $violations[] = "{$path} names the system actor '{$name}' outside '{$module}:<what>'";
            }
        }
    }

    return $violations;
}

/**
 * Modules whose every Action has a row rule (their former per-module
 * copies pinned it): Agenda, Content, Gallery, Sponsoring.
 *
 * @return list<string>
 */
function authorizationRowRuleModules(): array
{
    return ['agenda', 'content', 'gallery', 'sponsoring'];
}

/**
 * @param  array<string, string>  $sources
 * @return list<string>
 */
function authorizationRowRuleViolations(array $sources): array
{
    $violations = [];

    foreach ($sources as $path => $source) {
        if (str_contains($path, '/Concerns/')) {
            continue;
        }

        if (preg_match('/^final\s+class\s+\w+[^{]*\bimplements\b(?=[^{]*\bAuthorizesRows\b)(?=[^{]*\bAuthorizingAction\b)/m', $source) !== 1) {
            $violations[] = "{$path} is an Action of a row-rule module without AuthorizesRows";
        }
    }

    return $violations;
}

/**
 * The only files allowed to touch a Laravel gate or ask a principal for a
 * permission, each with its reason.
 *
 * @return array<string, string> relative path => reason
 */
function authorizationGateAllowlist(): array
{
    return [
        'app-modules/platform/src/Authorization/Actor.php' => 'the capability primitive: the one place that asks the principal',
        'app/Providers/ObservabilityServiceProvider.php' => 'Pulse, Horizon and Telescope accept only a Laravel gate',
    ];
}

/**
 * Every PHP file below `app-modules/<module>/src/<relative>`, recursive.
 *
 * @return array<string, string> relative path => contents
 */
function authorizationSources(string $module, string $relative): array
{
    $path = projectPath("app-modules/{$module}/src/{$relative}");

    if (! is_dir($path)) {
        return [];
    }

    $files = [];

    foreach (Finder::create()->files()->in($path)->name('*.php') as $file) {
        $files[str_replace(projectPath().'/', '', (string) $file->getRealPath())] = $file->getContents();
    }

    ksort($files);

    return $files;
}

/** The planted fixture `tests/Fixtures/AuthorizationGuard/<relative>` as a one-entry source map. */
function authorizationFixture(string $relative): array
{
    $path = 'tests/Fixtures/AuthorizationGuard/'.$relative;

    return [$path => (string) file_get_contents(projectPath($path))];
}

/**
 * Source without comments, so a docblock that names `Gate::authorize` is not
 * a violation. Tokenised, not regex-stripped: a `/*` or `//` inside a string
 * literal is not a comment, and cutting from it would hide real code.
 */
function authorizationCode(string $source): string
{
    $code = '';

    foreach (token_get_all($source) as $token) {
        if (is_array($token)) {
            if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= $token[1];

            continue;
        }

        $code .= $token;
    }

    return $code;
}

/**
 * Rule 1, Actions: a final class implementing AuthorizingAction.
 *
 * @param  array<string, string>  $sources
 * @return list<string>
 */
function authorizationActionViolations(array $sources): array
{
    $violations = [];

    foreach ($sources as $path => $source) {
        if (str_contains($path, '/Concerns/')) {
            continue;
        }

        if (preg_match('/^(?:abstract\s+)?final\s+class\s+\w+[^{]*\bimplements\b[^{]*\bAuthorizingAction\b/m', $source) !== 1) {
            $violations[] = "{$path} is in src/Actions but is not a final AuthorizingAction";
        }
    }

    return $violations;
}

/**
 * Rule 1, Queries: a final class implementing Query.
 *
 * @param  array<string, string>  $sources
 * @return list<string>
 */
function authorizationQueryViolations(array $sources): array
{
    $violations = [];

    foreach ($sources as $path => $source) {
        if (preg_match('/^(?:abstract\s+)?final\s+class\s+\w+[^{]*\bimplements\b[^{]*\bQuery\b/m', $source) !== 1) {
            $violations[] = "{$path} is in src/Queries but does not implement Query";
        }
    }

    return $violations;
}

/**
 * Rule 2: a controller neither checks a gate, nor runs an Action itself, nor
 * reaches past a Query to a model. `ModuleGate::` is the module switch, not
 * the Gate facade; a model imported only as a type hint is fine, a static
 * call or `new` on it is not — under its own name, an alias, a group import,
 * a namespace import or a namespace alias (#560).
 *
 * @param  array<string, string>  $sources
 * @return list<string>
 */
function authorizationControllerViolations(array $sources): array
{
    $violations = [];

    foreach ($sources as $path => $source) {
        $code = authorizationCode($source);

        if (preg_match('/(?<![A-Za-z])Gate::/', $code) === 1) {
            $violations[] = "{$path} uses the Gate facade";
        }

        foreach (['->authorize(', '->handle('] as $needle) {
            if (str_contains($code, $needle)) {
                $violations[] = "{$path} uses {$needle}";
            }
        }

        // Every `X::` and `new X` target, resolved the way PHP resolves it
        // (`authorizationResolveClass()`): its own name, an alias, a group
        // import, a namespace import or a namespace alias (#560). Exactly one
        // segment after `Models`: `Models\Scopes\*` and `Models\Concerns\*`
        // are mechanism, not models.
        $namespace = preg_match('/^namespace\s+([\w\\\\]+);/m', $code, $declared) === 1 ? $declared[1] : '';
        $imports = authorizationImports($code);

        preg_match_all('/(?<![\w\\\\$])(\\\\?\w+(?:\\\\\w+)*)::(?!class\b)|(?<![\w\\\\$])new\s+(\\\\?\w+(?:\\\\\w+)*)/', $code, $targets, PREG_SET_ORDER);

        $reported = [];

        foreach ($targets as $target) {
            $written = ($target[1] ?? '') !== '' ? $target[1] : ($target[2] ?? '');
            $resolved = authorizationResolveClass($written, $imports, $namespace);

            if (preg_match('/^Konventix\\\\\w+\\\\Models\\\\\w+$/', $resolved) !== 1 || isset($reported[$resolved.'|'.$written])) {
                continue;
            }

            $reported[$resolved.'|'.$written] = true;
            $shown = preg_match('/^\\\\?Konventix\\\\/', $written) === 1 ? (string) substr(strrchr($resolved, '\\'), 1) : $written;
            $violations[] = "{$path} reaches the {$shown} model directly instead of through a Query";
        }
    }

    return $violations;
}

/**
 * Rule 3: a Job, Listener or Console class that imports an authorizing
 * Action must not run it with ->handle() — through a typed property or
 * parameter, or through `app(X::class)` / `resolve(X::class)`.
 *
 * @param  array<string, string>  $sources
 * @param  list<string>  $actions  fully-qualified AuthorizingAction classes
 * @return list<string>
 */
function authorizationDispatchViolations(array $sources, array $actions): array
{
    $violations = [];

    foreach ($sources as $path => $source) {
        $code = authorizationCode($source);

        foreach ($actions as $fqcn) {
            $name = substr($fqcn, strrpos($fqcn, '\\') + 1);

            if (! str_contains($code, 'use '.$fqcn.';')) {
                continue;
            }

            $receivers = ['(?:app|resolve)\(\s*'.$name.'::class\s*\)->handle\('];

            if (preg_match_all('/\b'.$name.'\s+\$(\w+)/', $code, $variables) > 0) {
                foreach ($variables[1] as $variable) {
                    $receivers[] = '\$(?:this->)?'.$variable.'->handle\(';
                }
            }

            if (preg_match('/'.implode('|', $receivers).'/', $code) === 1) {
                $violations[] = "{$path} calls {$name}->handle() instead of dispatching it";
            }
        }
    }

    return $violations;
}

/**
 * Rule 4: no Gate facade or contract, no policy registration, no permission
 * asked of a user — by the shape of the receiver (a variable named for a user,
 * principal, member, account, operator or admin; `$this->user`; `->user()`;
 * `Auth::user()`), not by a list of spellings. `$actor->can(`,
 * `$viewer->can(`, `$dispatcher->can(` and `Actor::fromPrincipal($user)->can(`
 * are the sanctioned forms and do not match.
 *
 * @param  array<string, string>  $sources
 * @param  list<string>  $allowed  relative paths exempt from the rule
 * @return list<string>
 */
function authorizationGateViolations(array $sources, array $allowed = []): array
{
    $violations = [];

    foreach ($sources as $path => $source) {
        if (in_array($path, $allowed, true)) {
            continue;
        }

        $code = authorizationCode($source);

        foreach ([
            '/^use\s+Illuminate\\\\Support\\\\Facades\\\\Gate;/m' => 'imports the Gate facade',
            '/^use\s+Illuminate\\\\Contracts\\\\Auth\\\\Access\\\\Gate;/m' => 'imports the Gate contract',
            '/(?<![A-Za-z])Gate::policy\(/' => 'registers a policy',
            '/(?:\$\w*(?:[uU]ser|[pP]rincipal|[mM]ember|[aA]ccount|[oO]perator|[aA]dmin)\w*|\$this->(?:user|principal)|->user\(\)|Auth::user\(\))\??->(?:can|cannot|hasPermissionTo)\(/' => 'asks a user for a permission',
        ] as $pattern => $what) {
            if (preg_match($pattern, $code) === 1) {
                $violations[] = "{$path} {$what}";
            }
        }
    }

    return $violations;
}

it('authorization guard: rule 1 fails on a planted Action and a planted Query, and passes a conforming one', function (): void {
    $conforming = [
        'app-modules/x/src/Actions/Ok.php' => "<?php\nfinal class Ok implements AuthorizesRows, AuthorizingAction\n{\n}\n",
        'app-modules/x/src/Actions/Concerns/Helper.php' => "<?php\ntrait Helper\n{\n}\n",
    ];

    expect(authorizationActionViolations(authorizationFixture('Actions/PlantedAction.php.stub')))->toHaveCount(1)
        ->and(authorizationQueryViolations(authorizationFixture('Queries/PlantedQuery.php.stub')))->toHaveCount(1)
        ->and(authorizationActionViolations($conforming))->toBe([])
        ->and(authorizationQueryViolations(['app-modules/x/src/Queries/Ok.php' => "<?php\nfinal class Ok implements Query\n{\n}\n"]))->toBe([]);
});

it('authorization guard: rule 2 fails on a planted controller that checks a gate, runs an Action and reads a model', function (): void {
    $violations = implode("\n", authorizationControllerViolations(authorizationFixture('Http/Controllers/PlantedController.php.stub')));

    expect($violations)->toContain('uses the Gate facade')
        ->toContain('uses ->authorize(')
        ->toContain('uses ->handle(')
        ->toContain('reaches the Order model directly')
        ->and(authorizationControllerViolations([
            'app-modules/x/src/Http/Controllers/Ok.php' => "<?php\nuse Konventix\\Commerce\\Models\\Order;\nfinal class Ok\n{\n    // Gate::authorize was here\n    public function show(Order \$order, ModuleGate \$gate, ActionDispatcher \$dispatcher): mixed\n    {\n        \$dispatcher->assertAllowed(Cap::X);\n\n        return \$gate->x(ModuleGate::class);\n    }\n}\n",
        ]))->toBe([])
        ->and(authorizationControllerViolations([
            'app-modules/x/src/Http/Controllers/Bad.php' => "<?php\nfinal class Bad\n{\n    public function show(\$dispatcher): void\n    {\n        \$dispatcher->authorize(Cap::X);\n    }\n}\n",
        ]))->toHaveCount(1);
});

it('authorization guard: rule 3 fails on a planted listener that runs an authorizing Action with ->handle()', function (): void {
    $actions = authorizingActionClasses();

    expect($actions)->toContain('Konventix\Sponsoring\Actions\SyncCompetitionSponsors')
        ->and(authorizationDispatchViolations(authorizationFixture('Listeners/PlantedListener.php.stub'), $actions))->toHaveCount(1)
        ->and(authorizationDispatchViolations([
            'app-modules/x/src/Listeners/Ok.php' => "<?php\nuse Konventix\\Sponsoring\\Actions\\SyncCompetitionSponsors;\nfinal class Ok\n{\n    public function handle(object \$event): void\n    {\n        \$this->dispatcher->as(Actor::system('x:y'))->dispatch(SyncCompetitionSponsors::class, \$event->summary, []);\n    }\n}\n",
        ], $actions))->toBe([]);
});

it('authorization guard: rule 4 fails on a planted provider that imports the Gate, registers a policy and asks a user, unless allowlisted', function (): void {
    $planted = authorizationFixture('Providers/PlantedProvider.php.stub');
    $violations = implode("\n", authorizationGateViolations($planted));

    expect($violations)->toContain('imports the Gate facade')
        ->toContain('registers a policy')
        ->toContain('asks a user for a permission')
        ->and(authorizationGateViolations($planted, array_keys($planted)))->toBe([])
        ->and(authorizationGateViolations(['app-modules/x/src/Ok.php' => "<?php\n\$allowed = Actor::fromPrincipal(\$user)->can(Permission::X) && \$dispatcher->can(Y::class) && \$actor->can('z');\n"]))->toBe([]);
});

it('authorization guard: the comment filter strips comments but keeps code behind a /* inside a string', function (): void {
    $hidden = [
        'app-modules/x/src/Http/Controllers/Hidden.php' => "<?php\nfinal class Hidden\n{\n    public function a(): void\n    {\n        \$glob = 'cache/*';\n        Gate::authorize('x');\n    }\n\n    /** closes the comment the old filter saw start in the string above */\n    public function b(): void {}\n}\n",
    ];
    $commented = [
        'app-modules/x/src/Http/Controllers/Commented.php' => "<?php\nfinal class Commented\n{\n    // Gate::authorize('line')\n    # Gate::authorize('hash')\n    /* Gate::authorize('block') */\n    /** Gate::authorize('doc'); \$url = 'http://example.test'; */\n    public function a(): string\n    {\n        return 'http://example.test';\n    }\n}\n",
    ];

    expect(authorizationControllerViolations($hidden))->toBe(['app-modules/x/src/Http/Controllers/Hidden.php uses the Gate facade'])
        ->and(authorizationControllerViolations($commented))->toBe([]);
});

it('authorization guard: rule 4 asks every spelling of a user receiver, and still passes actors and the dispatcher', function (string $call): void {
    $path = 'app-modules/x/src/Bad.php';

    expect(authorizationGateViolations([$path => "<?php\nif ({$call}('x')) {\n}\n"]))->toBe(["{$path} asks a user for a permission"]);
})->with([
    '$member->can(',
    '$account->cannot(',
    '$operatorUser?->can(',
    '$currentUser->hasPermissionTo(',
    '$this->user->can(',
    '$this->principal?->can(',
    '$request->user()?->can(',
    'auth()->user()->can(',
    'Auth::user()->can(',
]);

it('authorization guard: rule 4 does not mistake an actor, a viewer or the dispatcher for a user', function (): void {
    expect(authorizationGateViolations(['app-modules/x/src/Ok.php' => "<?php\n\$a = \$viewer->can(X::capability()) && \$asViewer->can(Y::class, \$event) && \$actor->can('z') && \$dispatcher->can(W::class) && Actor::fromPrincipal(\$user)->can(P::X);\n"]))->toBe([]);
});

it('authorization guard: every allowlisted file exists and still needs its exception', function (): void {
    foreach (authorizationGateAllowlist() as $path => $reason) {
        expect($reason)->not->toBe('')
            ->and(is_file(projectPath($path)))->toBeTrue("{$path} is allowlisted but missing")
            ->and(authorizationGateViolations([$path => (string) file_get_contents(projectPath($path))]))->not->toBe([], "{$path} no longer needs its exception: drop it from authorizationGateAllowlist()");
    }
});

it('authorization guard: rule 5 fails on a planted navigation entry with a permission, and passes the real three', function (): void {
    expect(authorizationNavigationViolations(authorizationFixture('Navigation/PlantedNavigationItem.php.stub')))->toHaveCount(1)
        ->and(authorizationNavigationViolations(authorizationEntryClasses()))->toBe([]);
});

it('authorization guard: rule 6 fails on an actor named for another module and on an unprefixed constant', function (): void {
    $violations = authorizationActorNameViolations('x', authorizationFixture('Actors/PlantedActor.php.stub'));

    expect($violations)->toHaveCount(2)
        ->and(implode("\n", $violations))->toContain("'other:thing'")->toContain("'no-prefix'")
        ->and(authorizationActorNameViolations('x', ['app-modules/x/src/Ok.php' => "<?php\n// Actor::system('<module>:<what>')\n\$a = Actor::system('x:fine-1');\n"]))->toBe([]);
});

it('authorization guard: the row-rule pin fails on a planted Action without AuthorizesRows', function (): void {
    expect(authorizationRowRuleViolations(authorizationFixture('Actions/PlantedRowlessAction.php.stub')))->toHaveCount(1);
});

it('authorization guard: the module list is the app-modules directory listing', function (): void {
    expect(authorizationModules())->toContain('identity', 'compliance', 'platform', 'competition', 'newsletter')
        ->and(count(authorizationModules()))->toBe(count(glob(projectPath('app-modules/*'), GLOB_ONLYDIR) ?: []));
});

/**
 * The three entry classes rule 5 reads.
 *
 * @return array<string, string> relative path => contents
 */
function authorizationEntryClasses(): array
{
    $files = [];

    foreach (['Navigation/NavigationItem.php', 'Hub/HubCard.php', 'Hub/HubLink.php'] as $relative) {
        $path = "app-modules/platform/src/{$relative}";
        $files[$path] = (string) file_get_contents(projectPath($path));
    }

    return $files;
}

it('authorization guard: every module and the host keep their Actions, Queries, controllers, jobs, permission checks, entries and actors on the pattern', function (): void {
    $actions = authorizingActionClasses();
    $violations = [];
    $inspected = ['actions' => 0, 'queries' => 0, 'controllers' => 0, 'dispatching' => 0, 'actors' => 0];
    $rowRuleActions = [];

    foreach (authorizationModules() as $module) {
        $actionFiles = authorizationSources($module, 'Actions');
        $queryFiles = authorizationSources($module, 'Queries');
        $controllerFiles = authorizationSources($module, 'Http/Controllers');
        $dispatchingFiles = [...authorizationSources($module, 'Jobs'), ...authorizationSources($module, 'Listeners'), ...authorizationSources($module, 'Console')];
        $moduleFiles = is_dir(projectPath("app-modules/{$module}/src")) ? phpSources("app-modules/{$module}/src") : [];

        $inspected['actions'] += count($actionFiles);
        $inspected['queries'] += count($queryFiles);
        $inspected['controllers'] += count($controllerFiles);
        $inspected['dispatching'] += count($dispatchingFiles);
        $inspected['actors'] += count($moduleFiles);

        if (in_array($module, authorizationRowRuleModules(), true)) {
            $rowRuleActions[$module] = count($actionFiles);
        }

        $violations = [
            ...$violations,
            ...authorizationActionViolations($actionFiles),
            ...authorizationQueryViolations($queryFiles),
            ...authorizationControllerViolations($controllerFiles),
            ...authorizationDispatchViolations($dispatchingFiles, $actions),
            ...authorizationGateViolations($moduleFiles, array_keys(authorizationGateAllowlist())),
            ...authorizationActorNameViolations($module, $moduleFiles),
            ...(in_array($module, authorizationRowRuleModules(), true) ? authorizationRowRuleViolations($actionFiles) : []),
        ];
    }

    // The host: its controllers, its commands, and every file for rule 4.
    $violations = [
        ...$violations,
        ...authorizationControllerViolations(authorizationHostSources('Http/Controllers')),
        ...authorizationDispatchViolations(authorizationHostSources('Console'), $actions),
        ...authorizationGateViolations(phpSources('app'), array_keys(authorizationGateAllowlist())),
        ...authorizationNavigationViolations(authorizationEntryClasses()),
    ];

    // A guard that iterates nothing passes forever.
    // Floors, measured at 21 modules / 565 Actions / 269 Queries / 261
    // controllers / 271 jobs, listeners and commands / 3531 files (0.32.1):
    // a renamed directory or an empty glob cannot pass silently, a few
    // percent below today so ordinary growth never trips them.
    expect(count(authorizationModules()))->toBeGreaterThanOrEqual(21)
        ->and($inspected['actions'])->toBeGreaterThanOrEqual(500)
        ->and($inspected['queries'])->toBeGreaterThanOrEqual(240)
        ->and($inspected['controllers'])->toBeGreaterThanOrEqual(230)
        ->and($inspected['dispatching'])->toBeGreaterThanOrEqual(240)
        ->and($inspected['actors'])->toBeGreaterThanOrEqual(3000)
        ->and(array_keys($rowRuleActions))->toBe(authorizationRowRuleModules())
        ->and(array_filter($rowRuleActions, fn (int $count): bool => $count === 0))->toBe([], 'A row-rule module with no Actions pins nothing.')
        ->and(authorizationHostSources('Http/Controllers'))->not->toBeEmpty()
        ->and(authorizationHostSources('Console'))->not->toBeEmpty()
        ->and(authorizationEntryClasses())->toHaveCount(3)
        ->and($violations)->toBe([], implode("\n", ['ADR-0015: a module or the host slipped off the pattern.', ...$violations]));
});

it('keeps the unchecked OpenCart doorway closed in Commerce (#436)', function (): void {
    // The needle is assembled so this file does not match itself.
    $needle = 'OpenCart::'.'for(';
    $violations = [];
    $inspected = 0;

    foreach (['src', 'tests'] as $dir) {
        foreach (Finder::create()->files()->in(projectPath('app-modules/commerce/'.$dir))->name('*.php') as $file) {
            $inspected++;

            if (str_contains(authorizationCode($file->getContents()), $needle)) {
                $violations[] = $file->getRelativePathname();
            }
        }
    }

    expect($inspected)->toBeGreaterThan(0)
        ->and($violations)->toBe([], "OpenCart has no static doorway; use the dispatcher or app(OpenCart::class)->handle():\n".implode("\n", $violations));
});

it('dispatches Gallery\'s moderation removal as gallery:moderation, never with ->handle()', function (): void {
    $source = authorizationCode((string) file_get_contents(projectPath('app-modules/gallery/src/Interactions/GalleryImageSubjectType.php')));

    expect($source)->toContain("Actor::system('gallery:moderation')")
        ->and($source)->not->toContain('->handle(');
});

it('lets Community listeners, commands and subject types reach Actions only as a named community: system actor', function (): void {
    $violations = [];
    $inspected = 0;

    foreach (['Listeners', 'Console', 'Interactions', 'Hub', 'Rooms'] as $directory) {
        foreach (authorizationSources('community', $directory) as $path => $source) {
            $inspected++;
            $code = authorizationCode($source);

            if (str_contains($code, '->dispatch(') && ! str_contains($code, "Actor::system('community:")) {
                $violations[] = "{$path} dispatches without Actor::system('community:…')";
            }
        }
    }

    expect($inspected)->toBeGreaterThan(0)
        ->and($violations)->toBe([], implode("\n", $violations));
});

it('keeps SendMessage the single funnel to the wire: no direct Mail, Notification or notify() outside Messaging', function (): void {
    // Spec §4.4: imports send nothing because everything that sends goes
    // through Messaging's SendMessage, which checks ImportContext. Anything
    // that reaches the mailer directly would bypass that guard.
    $allowed = [
        'app-modules/messaging/src/Channels/',
        'app-modules/messaging/src/Mail/',
        // Auth mails (verify/reset) sent through the identity AuthMailer
        // via the Notifiable trait; user-initiated, never part of an import.
        'app-modules/identity/src/Models/User.php',
        // A dry run fakes the mailer and the notification channels at the wire (#735): it closes the door, it never opens it.
        'app-modules/platform/src/DryRun/',
    ];

    $needles = [
        'Illuminate\Support\Facades\Mail',
        'Illuminate\Support\Facades\Notification',
        'Illuminate\Notifications\Notifiable',
    ];

    $finder = Finder::create()->files()->name('*.php')
        ->in([projectPath('app-modules'), projectPath('app')])
        ->path('#(^|/)(src|app)/#')
        ->notPath('#(^|/)(tests|database|vendor|node_modules)/#');

    $inspected = 0;
    $violations = [];

    foreach ($finder as $file) {
        $relative = str_replace(projectPath().'/', '', $file->getPathname());

        if (collect($allowed)->contains(fn (string $prefix): bool => str_starts_with($relative, $prefix))) {
            continue;
        }

        $inspected++;
        $source = $file->getContents();

        foreach ($needles as $needle) {
            if (str_contains($source, $needle)) {
                $violations[] = "{$relative} uses {$needle}";
            }
        }

        // `$this->notify(` is a module's own method, not Notifiable's.
        if (preg_match('/(?<!\$this)->notify\(/', $source) === 1) {
            $violations[] = "{$relative} calls ->notify(";
        }
    }

    expect($inspected)->toBeGreaterThan(100)
        ->and($violations)->toBe([]);
});

it('keeps Platform interactions and audience code free of every other module', function (): void {
    $violations = [];

    foreach (moduleSourceFiles() as $file) {
        if ($file['module'] !== 'Platform' || ! preg_match('#/src/(Interactions|Audience|Actions/Interactions|Data/Interactions|Http/Controllers/Interactions)/#', $file['path'])) {
            continue;
        }

        foreach ($file['imports'] as $import) {
            $module = explode('\\', $import)[1] ?? null;

            // Compliance's audit contract is the one sanctioned door (ADR-0004 exceptions above).
            if ($module !== 'Platform' && ! str_starts_with($import, 'Konventix\\Compliance\\Audit\\')) {
                $violations[] = "{$file['path']} imports {$import}";
            }
        }
    }

    expect($violations)->toBe([], "Platform's interactions ask modules through SubjectType and EventAudience only (ADR-0076, D-INT-02):\n".implode("\n", $violations));
});

it('keeps the gallery module to Platform and other modules\' events', function (): void {
    $violations = [];

    foreach (moduleSourceFiles() as $file) {
        if ($file['module'] !== 'Gallery') {
            continue;
        }

        foreach ($file['imports'] as $import) {
            $segments = explode('\\', $import);

            // Compliance's audit contract is the sanctioned door for the audit event (ADR-0004 exceptions, #685).
            if (! in_array($segments[1] ?? null, ['Gallery', 'Platform'], true) && ($segments[2] ?? null) !== 'Events' && ! str_starts_with($import, 'Konventix\\Compliance\\Audit\\')) {
                $violations[] = "{$file['path']} imports {$import}";
            }
        }
    }

    expect($violations)->toBe([], "Gallery reaches other modules through Platform contracts and events only (ADR-0077):\n".implode("\n", $violations));
});

it('never builds a library media URL in Competition, so a proof can only be reached through its own routes', function (): void {
    // Only code is judged: comments may name the route. Token-based, so a
    // `//` inside a string (a URL) neither hides code nor counts as a comment.
    $codeOf = static function (string $source): string {
        $code = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    };

    $libraryUrlIn = static function (string $source) use ($codeOf): bool {
        $code = $codeOf($source);

        return preg_match('/platform\.media\.show|(?:->|\?->|::)\s*(?:urlFor|urlsFor|publicUrl|publicUrls|referenceFor|dataUriFor|dataUriForPreferring)\s*\(/', $code) === 1;
    };

    // The guard itself: instance, nullsafe and static calls and the route name
    // are caught; a comment or doc comment naming them is not.
    expect($libraryUrlIn('<?php $library->urlFor($id);'))->toBeTrue()
        ->and($libraryUrlIn('<?php $library?->urlsFor($ids);'))->toBeTrue()
        ->and($libraryUrlIn('<?php MediaLibrary::urlFor($id);'))->toBeTrue()
        ->and($libraryUrlIn("<?php route('platform.media.show');"))->toBeTrue()
        ->and($libraryUrlIn("<?php \$u = 'https://x.test'; \$library->urlFor(\$id);"))->toBeTrue()
        ->and($libraryUrlIn("<?php // \$library->urlFor(\$id);\n/* ->publicUrl( */\n/** ::urlFor( */"))->toBeFalse();

    $violations = [];

    // One sanctioned doorway (competition sponsors and prizes design §5,
    // ruling R5): prize pictures are library images, and `PrizePictures`
    // asks for library-access URLs only. It must keep saying so — in code,
    // not in a comment.
    $doorways = ['app-modules/competition/src/Prizes/PrizePictures.php'];

    foreach (Finder::create()->files()->in(projectPath('app-modules/competition/src'))->name('*.php') as $file) {
        $relative = str_replace(projectPath().'/', '', $file->getRealPath());

        if (in_array($relative, $doorways, true)) {
            $code = $codeOf($file->getContents());

            expect($code)->toContain('MediaAccess::Library');

            // Every library-URL call in the doorway names Library: a second
            // call with Public (or none) would hand out an unprotected URL.
            preg_match_all('/->(?:urlFor|urlsFor)\(([^;]*)\)\s*;/s', $code, $calls);
            expect($calls[1])->not->toBeEmpty();

            foreach ($calls[1] as $arguments) {
                expect($arguments)->toContain('MediaAccess::Library');
            }

            continue;
        }

        if ($libraryUrlIn($file->getContents())) {
            $violations[] = $relative;
        }
    }

    expect($violations)->toBe([], "A proof is protected media: Competition links it through competition.proofs.show / admin.competitions.proofs.show only (#322, ADR-0077):\n".implode("\n", $violations));
});

/**
 * #516 / step-5 R69: every capability a module declares is checked
 * somewhere. A capability nobody checks is a promise the role editor makes
 * and the code never keeps. A consumer is a file under app-modules/x/src or
 * app/ — not the enum, not a `defaultRoles()` grant list — naming the case
 * (`<Alias>::<Case>`) or its string value.
 *
 * @return array<string, string> capability => why it may stay unchecked
 */
function capabilitiesDeclaredAhead(): array
{
    return [
        'competition.view-entrant-contacts' => 'declared ahead so Competition\'s default roles are complete before the contact view exists (its enum docblock, design §11/§14)',
    ];
}

/**
 * The classes a source imports, as local name => fully-qualified class
 * (#560): single imports, aliases (`use A\B as C;`), group imports
 * (`use A\{B, C as D};`, `use A\{Sub\B};`, multi-line, trailing comma).
 * `use function` and `use const` import no class; a trait `use` inside a
 * class body is indented and never matches the line start.
 *
 * @return array<string, string>
 */
function authorizationImports(string $code): array
{
    $imports = [];

    preg_match_all('/^use\s+(?!function\b|const\b)([^;]+);/m', $code, $statements);

    foreach ($statements[1] as $statement) {
        $statement = trim((string) preg_replace('/\s+/', ' ', $statement));
        $prefix = '';
        $members = explode(',', $statement);

        if (preg_match('/^\\\\?([\w\\\\]+)\\\\\{(.*)\}$/', $statement, $group) === 1) {
            $prefix = $group[1].'\\';
            $members = explode(',', $group[2]);
        }

        foreach ($members as $member) {
            if (preg_match('/^\\\\?([\w\\\\]+)(?:\s+as\s+(\w+))?$/i', trim($member), $parts) !== 1) {
                continue;
            }

            $class = $prefix.$parts[1];
            $segments = explode('\\', $class);
            $imports[$parts[2] ?? end($segments)] = $class;
        }
    }

    return $imports;
}

/**
 * A class name as PHP resolves it in a file (#560): `\A\B` fully qualified,
 * a `Konventix\…` name as written (the guard's shorthand for an inline
 * reference), an imported or aliased first segment through the `use` lines,
 * anything else relative to the file's namespace.
 *
 * @param  array<string, string>  $imports  local name => class (`authorizationImports()`)
 */
function authorizationResolveClass(string $class, array $imports, string $namespace): string
{
    if (str_starts_with($class, '\\')) {
        return ltrim($class, '\\');
    }

    if (str_starts_with($class, 'Konventix\\')) {
        return $class;
    }

    $segments = explode('\\', $class);
    $first = array_shift($segments);

    if (isset($imports[$first])) {
        return implode('\\', [$imports[$first], ...$segments]);
    }

    return ltrim($namespace.'\\'.$class, '\\');
}

/**
 * The `Permission` cases a source names, as "<enum FQCN>::<Case>": the enum
 * is resolved the way PHP resolves it — through the file's `use` lines
 * (alias and group imports included, `authorizationImports()`), written
 * out, or relative to the file's namespace — so `ManageEntries` checked in
 * one module never satisfies another module's case of the same name
 * (#516, #560).
 *
 * @return list<string>
 */
function permissionCasesNamed(string $source, string $code): array
{
    $namespace = preg_match('/^namespace\s+([\w\\\\]+);/m', $code, $declared) === 1 ? $declared[1] : '';
    $imports = authorizationImports($code);
    $named = [];

    preg_match_all('/(?<![\w\\\\$])(\\\\?\w+(?:\\\\\w+)*)::(\w+)\b/', $code, $matches, PREG_SET_ORDER);

    foreach ($matches as [, $class, $case]) {
        $resolved = authorizationResolveClass($class, $imports, $namespace);

        if (preg_match('/^Konventix\\\\\w+\\\\Enums\\\\Permission$/', $resolved) === 1) {
            $named[] = "{$resolved}::{$case}";
        }
    }

    return $named;
}

/**
 * The capabilities nothing checks (#516), given the consumer sources (path =>
 * source: files under app-modules/x/src or app/, not the enums, not tests)
 * and the modules' `Enums/Permission.php` sources (path => source). A case
 * counts as checked when a consumer names it (`permissionCasesNamed()`) or
 * its string value; a `defaultRoles()` grant list is not a check, and a
 * declared-ahead capability is skipped.
 *
 * @param  array<string, string>  $consumers
 * @param  array<string, string>  $enums
 * @return array{named: list<string>, unchecked: list<string>}
 */
function capabilitiesUnchecked(array $consumers, array $enums): array
{
    $code = '';
    $named = [];

    foreach ($consumers as $source) {
        $stripped = authorizationCode($source);
        // A default role's grant list is not a check.
        $withoutRoles = preg_replace('/function\s+defaultRoles\s*\(\s*\)\s*:\s*array\s*\{.*?\n    \}/s', '', $stripped) ?? $stripped;
        $code .= "\n".$withoutRoles;
        $named = [...$named, ...permissionCasesNamed($source, $withoutRoles)];
    }

    $lookup = array_flip($named);
    $unchecked = [];

    foreach ($enums as $enumSource) {
        $enumNamespace = preg_match('/^namespace\s+([\w\\\\]+);/m', $enumSource, $namespace) === 1 ? $namespace[1] : '';
        preg_match_all("/case\s+(\w+)\s*=\s*'([^']+)'/", $enumSource, $cases, PREG_SET_ORDER);

        foreach ($cases as [, $case, $value]) {
            if (array_key_exists($value, capabilitiesDeclaredAhead())) {
                continue;
            }

            if (! isset($lookup["{$enumNamespace}\\Permission::{$case}"]) && ! str_contains($code, "'{$value}'")) {
                $unchecked[] = $value;
            }
        }
    }

    return ['named' => $named, 'unchecked' => $unchecked];
}

it('names every capability somewhere it is checked, not only in its enum or a default role (#516)', function (): void {
    $consumers = [];

    foreach (phpSources('app-modules', 'app') as $path => $source) {
        if (str_contains($path, '/tests/') || str_contains($path, '/database/') || str_ends_with($path, '/src/Enums/Permission.php')) {
            continue;
        }

        if (! str_starts_with($path, 'app/') && ! str_contains($path, '/src/')) {
            continue;
        }

        $consumers[$path] = $source;
    }

    $enums = [];

    foreach (glob(projectPath('app-modules/*/src/Enums/Permission.php')) ?: [] as $enum) {
        $enums[$enum] = (string) file_get_contents($enum);
    }

    $result = capabilitiesUnchecked($consumers, $enums);

    // A glob that finds no enum passes forever.
    expect($enums)->not->toBeEmpty()
        ->and($result['named'])->not->toBeEmpty()
        ->and($result['unchecked'])->toBe([], implode("\n", ['Capabilities nothing checks (#516): remove them, or check them.', ...$result['unchecked']]));
});

it('keeps every declared-ahead capability declared', function (): void {
    $declared = '';

    foreach (glob(projectPath('app-modules/*/src/Enums/Permission.php')) ?: [] as $enum) {
        $declared .= (string) file_get_contents($enum);
    }

    foreach (capabilitiesDeclaredAhead() as $capability => $reason) {
        expect($reason)->not->toBe('')
            ->and($declared)->toContain("'{$capability}'");
    }
});

it('authorization guard: rule 2 sees a model behind an alias or a group import (#560)', function (): void {
    $violations = implode("\n", authorizationControllerViolations([
        'app-modules/x/src/Http/Controllers/Aliased.php' => "<?php\nuse Konventix\\Commerce\\Models\\Order as PaidOrder;\nfinal class Aliased\n{\n    public function show(): mixed\n    {\n        return PaidOrder::query()->first();\n    }\n}\n",
        'app-modules/x/src/Http/Controllers/Grouped.php' => "<?php\nuse Konventix\\Commerce\\Models\\{Order, Payment as Money};\nfinal class Grouped\n{\n    public function show(): mixed\n    {\n        return [new Order, Money::query()->first()];\n    }\n}\n",
        'app-modules/x/src/Http/Controllers/Nested.php' => "<?php\nuse Konventix\\Commerce\\{Models\\Order};\nfinal class Nested\n{\n    public function show(): mixed\n    {\n        return Order::query()->first();\n    }\n}\n",
    ]));

    expect($violations)->toContain('Aliased.php reaches the PaidOrder model directly')
        ->toContain('Grouped.php reaches the Order model directly')
        ->toContain('Grouped.php reaches the Money model directly')
        ->toContain('Nested.php reaches the Order model directly')
        ->and(authorizationControllerViolations([
            'app-modules/x/src/Http/Controllers/TypeOnly.php' => "<?php\nuse Konventix\\Commerce\\Models\\{Order, Payment as Money};\nuse Konventix\\Platform\\Models\\Scopes\\BrandScope;\nfinal class TypeOnly\n{\n    public function show(Order \$order, Money \$money): array\n    {\n        return [Money::class, BrandScope::class];\n    }\n}\n",
        ]))->toBe([]);
});

it('resolves a Permission case through group imports, aliases and the file\'s own namespace, and nowhere else (#560)', function (): void {
    $content = 'Konventix\\Content\\Enums\\Permission::ManageEntries';
    $grouped = "<?php\nnamespace Konventix\\Gallery\\Http;\nuse Konventix\\Content\\Enums\\{Permission, EntryState};\nfinal class A\n{\n    public function x(): mixed\n    {\n        return Permission::ManageEntries;\n    }\n}\n";
    $nested = "<?php\nnamespace Konventix\\Gallery\\Http;\nuse Konventix\\Content\\{\n    Enums\\Permission as ContentPermission,\n};\nfinal class B\n{\n    public function x(): mixed\n    {\n        return ContentPermission::ManageEntries;\n    }\n}\n";
    $shortAlias = "<?php\nnamespace Konventix\\Gallery\\Http;\nuse Konventix\\Content\\Enums\\Permission as P;\nfinal class C\n{\n    public function x(): mixed\n    {\n        return P::ManageEntries;\n    }\n}\n";
    $sameNamespace = "<?php\nnamespace Konventix\\Content\\Enums;\nenum Role: string\n{\n    public function x(): mixed\n    {\n        return Permission::ManageEntries;\n    }\n}\n";
    $unimported = "<?php\nnamespace Konventix\\Gallery\\Http;\nfinal class D\n{\n    public function x(): mixed\n    {\n        return Permission::ManageEntries;\n    }\n}\n";

    expect(permissionCasesNamed($grouped, $grouped))->toBe([$content])
        ->and(permissionCasesNamed($nested, $nested))->toBe([$content])
        ->and(permissionCasesNamed($shortAlias, $shortAlias))->toBe([$content])
        ->and(permissionCasesNamed($sameNamespace, $sameNamespace))->toBe([$content])
        // Konventix\Gallery\Http\Permission is no Permission enum.
        ->and(permissionCasesNamed($unimported, $unimported))->toBe([]);
});

it('tells two modules\' Permission cases of the same name apart (#516, #560)', function (): void {
    $enums = [
        'app-modules/alpha/src/Enums/Permission.php' => "<?php\nnamespace Konventix\\Alpha\\Enums;\nenum Permission: string\n{\n    case ManageEntries = 'alpha.manage-entries';\n}\n",
        'app-modules/beta/src/Enums/Permission.php' => "<?php\nnamespace Konventix\\Beta\\Enums;\nenum Permission: string\n{\n    case ManageEntries = 'beta.manage-entries';\n}\n",
    ];
    $consumers = [
        'app-modules/alpha/src/Queries/EntriesQuery.php' => "<?php\nnamespace Konventix\\Alpha\\Queries;\nuse Konventix\\Alpha\\Enums\\{Permission, EntryState};\nfinal class EntriesQuery\n{\n    public static function capability(): mixed\n    {\n        return Permission::ManageEntries;\n    }\n}\n",
    ];

    expect(capabilitiesUnchecked($consumers, $enums)['unchecked'])->toBe(['beta.manage-entries']);
});

it('authorization guard: rule 2 sees a model behind a namespace import or a namespace alias (#560)', function (): void {
    $violations = implode("\n", authorizationControllerViolations([
        'app-modules/x/src/Http/Controllers/NamespaceImport.php' => "<?php\nnamespace Konventix\\X\\Http\\Controllers;\nuse Konventix\\Commerce\\Models;\nfinal class NamespaceImport\n{\n    public function show(): mixed\n    {\n        return Models\\Order::query()->first();\n    }\n}\n",
        'app-modules/x/src/Http/Controllers/NamespaceAlias.php' => "<?php\nnamespace Konventix\\X\\Http\\Controllers;\nuse Konventix\\Commerce\\Models as M;\nfinal class NamespaceAlias\n{\n    public function show(): mixed\n    {\n        return new M\\Order;\n    }\n}\n",
    ]));

    expect($violations)->toContain('NamespaceImport.php reaches the Models\\Order model directly')
        ->toContain('NamespaceAlias.php reaches the M\\Order model directly')
        ->and(authorizationControllerViolations([
            'app-modules/x/src/Http/Controllers/NamespaceTypeOnly.php' => "<?php\nnamespace Konventix\\X\\Http\\Controllers;\nuse Konventix\\Commerce\\Models;\nuse Konventix\\Commerce\\Models as M;\nfinal class NamespaceTypeOnly\n{\n    public function show(Models\\Order \$order, M\\Payment \$payment): array\n    {\n        return [Models\\Order::class, Models\\Scopes\\BrandScope::query()];\n    }\n}\n",
        ]))->toBe([]);
});

it('does not count a Permission case as checked for an enum file without a namespace (#516)', function (): void {
    $enums = [
        'app-modules/loose/src/Enums/Permission.php' => "<?php\nenum Permission: string\n{\n    case ManageEntries = 'loose.manage-entries';\n}\n",
    ];
    $consumers = [
        'app-modules/alpha/src/Queries/A.php' => "<?php\nnamespace Konventix\\Alpha\\Queries;\nuse Konventix\\Alpha\\Enums\\Permission;\nfinal class A\n{\n    public function x(): mixed\n    {\n        return Permission::ManageEntries;\n    }\n}\n",
        'scripts/bare.php' => "<?php\nfinal class Bare\n{\n    public function x(): mixed\n    {\n        return Permission::ManageEntries;\n    }\n}\n",
    ];

    // Fail safe: the unnamespaced enum is reported, no consumer's name matches it.
    expect(capabilitiesUnchecked($consumers, $enums)['unchecked'])->toBe(['loose.manage-entries'])
        ->and(permissionCasesNamed($consumers['scripts/bare.php'], $consumers['scripts/bare.php']))->toBe([]);
});

/*
|--------------------------------------------------------------------------
| The showcase seed runs from the production image
|--------------------------------------------------------------------------
|
| `konventix:seed --showcase` (#631, decision log Round 19) seeds staging,
| and staging runs the production image, which ships without `require-dev`
| (ADR-0049 §1): no fakerphp, so no `fake()` and no model factory, whose
| definitions all call it. A factory in the showcase would pass every test
| here and fail on staging, part-way through a run. So the showcase code
| under `database/seeders/Demo/Showcase/` (the slices included) may not name
| one, and may call into the older demo seeders only where the method it
| calls reaches none either: followed through the seeder's own methods and
| through the demo seeders it is built with. Nor may it call the demo
| seeders' operator-wide writers (D-DEMO-06).
|
*/

/**
 * A factory or Faker in code (comments stripped): the pattern that matched,
 * or null.
 */
function showcaseFactoryUse(string $code): ?string
{
    foreach ([
        '/::factory\s*\(/',
        '/\bFactory::new\s*\(/',
        '/\\\\Factories\\\\/',
        '/(?<![\w>$:])fake\s*\(/',
        '/\bFaker\\\\/i',
        '/->faker\b/',
    ] as $pattern) {
        if (preg_match($pattern, $code) === 1) {
            return $pattern;
        }
    }

    return null;
}

/**
 * PHP source without its comments and docblocks, which may well mention
 * `fake()` to say that it is not used.
 */
function showcaseCodeOnly(string $source): string
{
    $code = '';

    foreach (token_get_all(str_starts_with(ltrim($source), '<?php') ? $source : "<?php\n".$source) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) {
            continue;
        }

        $code .= is_array($token) ? $token[1] : $token;
    }

    return $code;
}

/**
 * Why `$class::$method()` is not safe to call from the showcase, or null:
 * the first factory or Faker use it reaches through its own class's methods
 * and through the demo seeders its constructor takes.
 *
 * @param  array<string, true>  $seen
 */
function showcaseDemoMethodFactoryUse(string $class, string $method, array &$seen = []): ?string
{
    if (isset($seen["{$class}::{$method}"]) || ! method_exists($class, $method)) {
        return null;
    }

    $seen["{$class}::{$method}"] = true;
    $reflection = new ReflectionMethod($class, $method);
    $lines = file((string) $reflection->getFileName()) ?: [];
    $body = showcaseCodeOnly(implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1)));

    $pattern = showcaseFactoryUse($body);

    if ($pattern !== null) {
        return "{$class}::{$method}() matches {$pattern}";
    }

    preg_match_all('/(?:\$this->|self::|static::)(\w+)\s*\(/', $body, $ownCalls);

    foreach (array_unique($ownCalls[1]) as $callee) {
        if (($found = showcaseDemoMethodFactoryUse($class, $callee, $seen)) !== null) {
            return $found;
        }
    }

    $collaborators = [];

    foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
        $type = $parameter->getType();

        if ($type instanceof ReflectionNamedType && str_starts_with($type->getName(), 'Database\\Seeders\\Demo\\')) {
            $collaborators[$parameter->getName()] = $type->getName();
        }
    }

    preg_match_all('/\$this->(\w+)->(\w+)\s*\(/', $body, $collaboratorCalls, PREG_SET_ORDER);

    foreach ($collaboratorCalls as [, $property, $callee]) {
        if (isset($collaborators[$property]) && ($found = showcaseDemoMethodFactoryUse($collaborators[$property], $callee, $seen)) !== null) {
            return $found;
        }
    }

    return null;
}

/**
 * The calls one showcase file makes on the older demo seeders (any class of
 * `Database\Seeders\Demo` outside `Showcase`): through a typed property or
 * parameter, `app(X::class)->m()`, a variable assigned from `app(X::class)`,
 * and static `X::m()`.
 *
 * @return list<array{string, string}> class => method pairs
 */
function showcaseDemoSeederCalls(string $source): array
{
    $code = showcaseCodeOnly($source);
    preg_match_all('/^use\s+(Database\\\\Seeders\\\\Demo\\\\(\w+))\s*;/m', $code, $imports, PREG_SET_ORDER);

    $classes = [];

    foreach ($imports as [, $class, $short]) {
        $classes[$short] = $class;
    }

    $calls = [];

    foreach ($classes as $short => $class) {
        $variables = [];
        preg_match_all('/\b'.$short.'\s+\$(\w+)/', $code, $typed);
        preg_match_all('/\$(\w+)\s*=\s*(?:app|resolve)\(\s*'.$short.'::class\s*\)/', $code, $resolved);
        array_push($variables, ...$typed[1], ...$resolved[1]);

        foreach (array_unique($variables) as $variable) {
            preg_match_all('/\$(?:this->)?'.$variable.'->(\w+)\s*\(/', $code, $methods);

            foreach ($methods[1] as $method) {
                $calls[] = [$class, $method];
            }
        }

        preg_match_all('/(?:app|resolve)\(\s*'.$short.'::class\s*\)->(\w+)\s*\(|\b'.$short.'::(?!class\b)(\w+)\s*\(/', $code, $direct, PREG_SET_ORDER);

        foreach ($direct as $match) {
            $calls[] = [$class, $match[1] !== '' ? $match[1] : $match[2]];
        }
    }

    return array_values(array_unique($calls, SORT_REGULAR));
}

it('keeps the showcase seed free of factories and Faker', function (): void {
    $sources = phpSources('database/seeders/Demo/Showcase');
    $offenders = [];

    foreach ($sources as $path => $source) {
        $pattern = showcaseFactoryUse(showcaseCodeOnly($source));

        if ($pattern !== null) {
            $offenders[] = "{$path} matches {$pattern}";
        }
    }

    expect($offenders)->toBe([])
        // The foundation's fifteen files and the six slices: a scan of nothing passes forever.
        ->and(count($sources))->toBeGreaterThanOrEqual(21)
        ->and(array_filter(array_keys($sources), fn (string $path): bool => str_contains($path, '/Showcase/Slices/')))->toHaveCount(6);
});

it('lets the showcase call only demo seeder methods that reach no factory and write nothing operator-wide', function (): void {
    // D-DEMO-06: the operator's footer, theme catalogue and console
    // favorites are not the showcase's to write, factory or not.
    $operatorWide = [
        'Database\\Seeders\\Demo\\DemoPlatformSeeder::seedFooter',
        'Database\\Seeders\\Demo\\DemoPlatformSeeder::seedThemeCatalogue',
        'Database\\Seeders\\Demo\\DemoPlatformSeeder::seedFavorites',
    ];
    $offenders = [];
    $calls = [];

    foreach (phpSources('database/seeders/Demo/Showcase') as $path => $source) {
        foreach (showcaseDemoSeederCalls($source) as [$class, $method]) {
            $calls[] = "{$class}::{$method}";

            if (in_array("{$class}::{$method}", $operatorWide, true)) {
                $offenders[] = "{$path} calls {$class}::{$method}(), an operator-wide write (D-DEMO-06)";
            } elseif (($found = showcaseDemoMethodFactoryUse($class, $method)) !== null) {
                $offenders[] = "{$path} calls {$class}::{$method}(), which reaches a factory: {$found}";
            }
        }

        foreach (['OperatorLegalTextsSeeder', 'DatabaseSeeder', "'db:seed'"] as $forbidden) {
            if (str_contains(showcaseCodeOnly($source), $forbidden)) {
                $offenders[] = "{$path} names {$forbidden}, which writes the dev baseline or operator-wide texts";
            }
        }
    }

    expect($offenders)->toBe([])
        // The foundation's own two, so the call scan is known to see calls.
        ->and($calls)->toContain('Database\\Seeders\\Demo\\DemoUserSeeder::enrol', 'Database\\Seeders\\Demo\\DemoMediaSeeder::handle');
});

it('follows a showcase call into the demo seeders it reaches', function (): void {
    // The guard's own proof, on today's seeders: enrol() is factory-free,
    // handle() creates its members by factory one private method down.
    expect(showcaseDemoMethodFactoryUse('Database\\Seeders\\Demo\\DemoUserSeeder', 'enrol'))->toBeNull()
        ->and(showcaseDemoMethodFactoryUse('Database\\Seeders\\Demo\\DemoUserSeeder', 'handle'))->toContain('DemoUserSeeder::seedMember() matches')
        ->and(showcaseDemoMethodFactoryUse('Database\\Seeders\\Demo\\DemoComplianceSeeder', 'handle'))->toContain('matches')
        ->and(showcaseFactoryUse(showcaseCodeOnly("<?php\n// fake() is not used here\n/** User::factory() */\n\$a = 1;\n")))->toBeNull()
        ->and(showcaseFactoryUse('$x = fake()->name();'))->not->toBeNull()
        ->and(showcaseFactoryUse('$x = User::factory()->create();'))->not->toBeNull()
        ->and(showcaseFactoryUse('$this->fakeClock(); $queue->fake();'))->toBeNull()
        ->and(showcaseDemoSeederCalls(<<<'PHP'
            <?php
            use Database\Seeders\Demo\DemoUserSeeder;
            use Database\Seeders\Demo\DemoPlatformSeeder;
            final class S
            {
                public function __construct(private readonly DemoUserSeeder $users) {}
                public function run(): void
                {
                    $this->users->enrol($a, $b, $c);
                    app(DemoPlatformSeeder::class)->seedFooter($operator);
                    $retro = DemoPlatformSeeder::retroNineties();
                    $platform = app(DemoPlatformSeeder::class);
                    $platform->seedRoles($brand, $members);
                }
            }
            PHP))->toBe([
            ['Database\\Seeders\\Demo\\DemoUserSeeder', 'enrol'],
            ['Database\\Seeders\\Demo\\DemoPlatformSeeder', 'seedRoles'],
            ['Database\\Seeders\\Demo\\DemoPlatformSeeder', 'seedFooter'],
            ['Database\\Seeders\\Demo\\DemoPlatformSeeder', 'retroNineties'],
        ]);
});

/*
|--------------------------------------------------------------------------
| Read models of Identity's personal data (#733)
|--------------------------------------------------------------------------
|
| `UserRegistered` and `UserProfileUpdated` carry a name, an e-mail address and
| a handle, and a module that projects them keeps a copy. P1 (#697) happened
| because `registration_registrants` held a name and an address and nothing
| cleared them on erasure. So a listener on either event must name, here, the
| way its copy is cleared on erasure and the way it is rebuilt, and both are
| checked against the code, not only listed.
|
| Adding a projection fails the first test below until it is listed; the second
| test then holds each entry to what it claims.
*/

/**
 * The one repair path every projection shares: it re-emits `UserProfileUpdated`
 * for every account, and each listener upserts from it. A projection that needs
 * its own command lists that instead.
 */
const PROFILE_REPLAY = [
    'command' => 'app-modules/identity/src/Console/ReplayProfilesCommand.php',
    'signature' => 'identity:replay-profiles',
    'provider' => 'app-modules/identity/src/Providers/IdentityServiceProvider.php',
];

/**
 * Listeners that hold no personal data of their own. Each needs a reason.
 *
 * @return array<string, string> listener class => why it keeps nothing
 */
function profileEventListenersHoldingNothing(): array
{
    return [
        'ForgetCrewSectionCache' => 'drops a cache entry; the copy it invalidates is StafferProfile, listed below',
    ];
}

/**
 * Every projection of an Identity name, address or handle.
 *
 * `erasure` is the class that clears the copy and `touches` the files that
 * name the model while doing it (they can differ: Competition's handler calls
 * `ForgetPerson`, Resources' listener calls `PublicSeatNames`). `registered`
 * is the provider that must wire the erasure class in, or it never runs.
 *
 * @return array<string, array{module: string, model: string, erasure: string, touches: list<string>, repair: array{command: string, signature: string, provider: string}}>
 */
function profileProjections(): array
{
    return [
        'ProjectPerson' => [
            'module' => 'admission', 'model' => 'Person', 'repair' => PROFILE_REPLAY,
            'erasure' => 'app-modules/admission/src/Gdpr/AdmissionGdprHandler.php',
            'touches' => ['app-modules/admission/src/Gdpr/AdmissionGdprHandler.php'],
        ],
        'ProjectCommunityProfile' => [
            'module' => 'community', 'model' => 'CommunityProfile', 'repair' => PROFILE_REPLAY,
            'erasure' => 'app-modules/community/src/Gdpr/CommunityGdprHandler.php',
            'touches' => ['app-modules/community/src/Gdpr/CommunityGdprHandler.php'],
        ],
        'ProjectParticipantProfile' => [
            'module' => 'competition', 'model' => 'ParticipantProfile', 'repair' => PROFILE_REPLAY,
            'erasure' => 'app-modules/competition/src/Gdpr/CompetitionGdprHandler.php',
            'touches' => ['app-modules/competition/src/Gdpr/ForgetPerson.php'],
        ],
        'ProjectAuthor' => [
            'module' => 'content', 'model' => 'Author', 'repair' => PROFILE_REPLAY,
            'erasure' => 'app-modules/content/src/Gdpr/ContentGdprHandler.php',
            'touches' => ['app-modules/content/src/Gdpr/ContentGdprHandler.php'],
        ],
        'ProjectRecipient' => [
            'module' => 'messaging', 'model' => 'Recipient', 'repair' => PROFILE_REPLAY,
            'erasure' => 'app-modules/messaging/src/Gdpr/MessagingGdprHandler.php',
            'touches' => ['app-modules/messaging/src/Gdpr/MessagingGdprHandler.php'],
        ],
        'ProjectRegistrant' => [
            'module' => 'registration', 'model' => 'Registrant', 'repair' => PROFILE_REPLAY,
            'erasure' => 'app-modules/registration/src/Gdpr/RegistrationGdprHandler.php',
            'touches' => ['app-modules/registration/src/Gdpr/RegistrationGdprHandler.php'],
        ],
        'ProjectSeatPerson' => [
            'module' => 'resources', 'model' => 'SeatPerson', 'repair' => PROFILE_REPLAY,
            'erasure' => 'app-modules/resources/src/Listeners/ForgetAnonymizedSeatPerson.php',
            'touches' => ['app-modules/resources/src/Support/PublicSeatNames.php'],
        ],
        'ProjectStafferProfile' => [
            'module' => 'staffing', 'model' => 'StafferProfile', 'repair' => PROFILE_REPLAY,
            'erasure' => 'app-modules/staffing/src/Gdpr/StaffingGdprHandler.php',
            'touches' => ['app-modules/staffing/src/Gdpr/StaffingGdprHandler.php'],
        ],
    ];
}

/**
 * Listener classes on the two events, by short name => the files that register
 * or declare them. Found two ways, so neither a provider registration nor a
 * handler picked up by type hint slips past.
 *
 * @param  array<string, string>  $sources
 * @return array<string, list<string>>
 */
function profileEventListeners(array $sources): array
{
    $found = [];

    foreach ($sources as $path => $contents) {
        // Identity emits the events; its own files are not listeners on them.
        if (str_starts_with($path, 'app-modules/identity/')) {
            continue;
        }

        if (preg_match_all('/Event::listen\(\s*(?:UserProfileUpdated|UserRegistered)::class,\s*\[?\s*(\w+)::class/', $contents, $m) > 0) {
            foreach ($m[1] as $class) {
                $found[$class][] = $path;
            }
        }

        if (str_contains($path, '/Listeners/')
            && preg_match('/function\s+\w+\([^)]*\b(?:UserProfileUpdated|UserRegistered)\b/', $contents) === 1) {
            $found[basename($path, '.php')][] = $path;
        }
    }

    return $found;
}

it('lists every listener on UserRegistered or UserProfileUpdated, with its erasure and repair path', function (): void {
    $listeners = array_keys(profileEventListeners(phpSources('app-modules', 'app')));
    $known = array_merge(array_keys(profileProjections()), array_keys(profileEventListenersHoldingNothing()));
    $unlisted = array_values(array_diff($listeners, $known));

    expect($unlisted)->toBe(
        [],
        'These listeners are on UserRegistered or UserProfileUpdated, which carry a name, an e-mail address '
        .'and a handle, but tests/Unit/ArchitectureTest.php does not know them: '.implode(', ', $unlisted).'. '
        .'A read model that copies them must be cleared when the person is erased and rebuilt by a repair command (P1, #697). '
        .'Add an entry to profileProjections() with the model, the GDPR handler or UserAnonymized listener that clears it, '
        .'and its repair command, or to profileEventListenersHoldingNothing() with the reason it stores nothing.',
    );

    // The list must not outlive the code: an entry for a listener that is gone hides the next real one.
    expect(array_values(array_diff($known, $listeners)))->toBe([], 'profileProjections() names a listener that no longer exists.')
        ->and(count($listeners))->toBeGreaterThan(7);
});

it('holds each listed projection to its erasure path and its repair path', function (): void {
    $sources = phpSources('app-modules');
    $listeners = profileEventListeners($sources);
    $problems = [];

    foreach (profileProjections() as $listener => $entry) {
        $module = $entry['module'];
        $model = $entry['model'];
        $providers = array_filter(
            $sources,
            fn (string $path): bool => str_starts_with($path, "app-modules/{$module}/src/Providers/"),
            ARRAY_FILTER_USE_KEY,
        );
        $providerCode = implode("\n", $providers);

        // The copy: the listener exists in the module and writes the model.
        $listenerPath = "app-modules/{$module}/src/Listeners/{$listener}.php";
        if (! isset($sources[$listenerPath])) {
            $problems[] = "{$listener}: {$listenerPath} does not exist";
        } elseif (preg_match("/^use Konventix\\\\\\w+\\\\Models\\\\{$model};/m", $sources[$listenerPath]) !== 1) {
            $problems[] = "{$listener}: does not import the {$model} model, so the entry's model is wrong";
        }

        // Erasure: the class exists, is wired in by the module's provider, and reaches the model.
        $erasure = $entry['erasure'];
        $erasureClass = basename($erasure, '.php');
        if (! isset($sources[$erasure])) {
            $problems[] = "{$listener}: erasure class {$erasure} does not exist";
        } elseif (! str_contains($providerCode, $erasureClass)) {
            $problems[] = "{$listener}: {$erasureClass} is never registered in the {$module} provider, so it never runs";
        }

        $reachesModel = false;
        foreach ($entry['touches'] as $touched) {
            if (! isset($sources[$touched])) {
                $problems[] = "{$listener}: {$touched} does not exist";
            } elseif (preg_match("/\\b{$model}::/", $sources[$touched]) === 1) {
                $reachesModel = true;
            }
        }
        if (! $reachesModel) {
            $problems[] = "{$listener}: nothing in ".implode(', ', $entry['touches'])." uses {$model}::, so erasure does not clear that copy";
        }

        // Repair: a registered command that re-emits the event the listener hears.
        $repair = $entry['repair'];
        $command = $sources[$repair['command']] ?? null;
        if ($command === null) {
            $problems[] = "{$listener}: repair command {$repair['command']} does not exist";
        } else {
            if (! str_contains($command, "'{$repair['signature']}")) {
                $problems[] = "{$listener}: {$repair['command']} no longer has the signature {$repair['signature']}";
            }
            if (! str_contains($sources[$repair['provider']] ?? '', basename($repair['command'], '.php').'::class')) {
                $problems[] = "{$listener}: the repair command is not registered in {$repair['provider']}";
            }
            if (! str_contains($command, 'new UserProfileUpdated(')) {
                $problems[] = "{$listener}: the repair command does not re-emit UserProfileUpdated";
            }
            $hearsReplay = false;
            foreach ($listeners[$listener] ?? [] as $path) {
                $hearsReplay = $hearsReplay || preg_match('/Event::listen\(\s*UserProfileUpdated::class,\s*\[?\s*'.$listener.'::class/', $sources[$path]) === 1;
            }
            if (! $hearsReplay) {
                $problems[] = "{$listener}: not registered for UserProfileUpdated, so {$repair['signature']} cannot rebuild it";
            }
        }
    }

    expect($problems)->toBe([]);
});

it('finds a listener by its registration and by its handler, and not in Identity\'s own files', function (): void {
    $found = profileEventListeners([
        'app-modules/billing/src/Providers/BillingServiceProvider.php' => 'Event::listen(UserProfileUpdated::class, ProjectPayer::class);',
        'app-modules/billing/src/Listeners/ProjectOther.php' => 'public function handle(UserRegistered|UserProfileUpdated $event): void {}',
        'app-modules/identity/src/Actions/UpdateOwnProfile.php' => 'function x() { event(new UserProfileUpdated()); }',
    ]);

    expect(array_keys($found))->toBe(['ProjectPayer', 'ProjectOther'])
        ->and(array_diff(array_keys($found), array_keys(profileProjections())))->toBe(['ProjectPayer', 'ProjectOther']);
});

/*
|--------------------------------------------------------------------------
| No hand-built serialization in controllers (ADR-0009, #746)
|--------------------------------------------------------------------------
|
| A controller answers through a `Data` class: `ListEnvelope::from($page,
| fn (Sponsor $s): array => SponsorData::ofModel($s)->toArray())` for a list,
| a `Data` object for a single answer. A `->map(fn ...)` that builds the
| response array by hand is what ADR-0009 forbids and what leaves the
| generated TypeScript types without a source.
|
| The cases that existed when the rule was enforced are recorded per file in
| tests/Baselines/controller-map.txt (a ratchet: counts only go down). A
| `->map` that is not serialization (it builds a lookup of ids, say) carries a
| `// map-ok: <reason>` comment on its own line or the line above; it is not
| counted. `ListEnvelope::from($page, fn ...)` never matches.
|
| `->through`, `->mapWithKeys`, `->flatMap` and `array_map` are the same thing
| under other names when their closure builds an array by hand, so they count
| too: a closure that opens an array within a few lines and names no `Data`
| class. `->through(fn (Foo $f) => FooData::ofModel($f))` doesn't count.
*/

/**
 * @param  array<string, string>  $sources  relative path => contents (the single phpSources() read)
 * @return array<string, int> path => number of unmarked hand-built `->map(fn|function)` calls and closures like it
 */
function controllerMapCounts(array $sources): array
{
    $counts = [];

    foreach ($sources as $path => $contents) {
        if (! str_contains($path, '/Http/Controllers/')) {
            continue;
        }

        $lines = explode("\n", $contents);

        foreach ($lines as $i => $line) {
            if (preg_match('/->map\(\s*(static\s+)?(fn|function)\b/', $line) !== 1 && ! closureBuildsArrayByHand($lines, $i)) {
                continue;
            }

            if (str_contains($line, '// map-ok:') || ($i > 0 && str_contains($lines[$i - 1], '// map-ok:'))) {
                continue;
            }

            $counts[$path] = ($counts[$path] ?? 0) + 1;
        }
    }

    ksort($counts);

    return $counts;
}

/**
 * @param  list<string>  $lines
 */
function closureBuildsArrayByHand(array $lines, int $i): bool
{
    if (preg_match('/(->through|->mapWithKeys|->flatMap|\barray_map)\(\s*(static\s+)?(fn|function)\b/', $lines[$i]) !== 1) {
        return false;
    }

    $closure = implode("\n", array_slice($lines, $i, 9));
    $firstLines = implode("\n", array_slice($lines, $i, 2));

    return ! str_contains($firstLines, 'Data::')
        && ! str_contains($firstLines, 'Data(')
        && preg_match('/=>\s*\[|return\s*\[/', $closure) === 1;
}

/**
 * @return array<string, int>
 */
function readGuardBaseline(string $file): array
{
    $baseline = [];

    foreach (file(projectPath("tests/Baselines/{$file}"), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        [$path, $count] = explode("\t", $line);
        $baseline[$path] = (int) $count;
    }

    return $baseline;
}

it('builds no new serialization by hand in a controller (ADR-0009)', function (): void {
    $counts = controllerMapCounts(phpSources('app-modules', 'app'));

    if (getenv('UPDATE_GUARD_BASELINES') === '1') {
        file_put_contents(
            projectPath('tests/Baselines/controller-map.txt'),
            implode('', array_map(fn (string $p, int $n): string => "{$p}\t{$n}\n", array_keys($counts), $counts)),
        );
    }

    $baseline = readGuardBaseline('controller-map.txt');
    $rose = [];
    $fell = [];

    foreach ($counts + $baseline as $path => $_) {
        $now = $counts[$path] ?? 0;
        $was = $baseline[$path] ?? 0;

        if ($now > $was) {
            $rose[] = "{$path}: {$was} -> {$now}";
        } elseif ($now < $was) {
            $fell[] = "{$path}: {$was} -> {$now}";
        }
    }

    // The baseline may be empty: every module is clean (#746). The file itself must stay, or the ratchet reads nothing.
    expect(is_file(projectPath('tests/Baselines/controller-map.txt')))->toBeTrue()
        ->and($rose)->toBe([], 'A controller serializes by hand (ADR-0009). Return a Data class instead: ListEnvelope::from($page, fn (Foo $f): array => FooData::ofModel($f)->toArray()) for a list. If this closure is not serialization, put "// map-ok: <reason>" on its line or the line above. Do NOT raise the baseline.')
        ->and($fell)->toBe([], 'A hand-built ->map is gone: lower tests/Baselines/controller-map.txt (UPDATE_GUARD_BASELINES=1 $KVX test <slug> tests/Unit/ArchitectureTest.php --filter="serialization by hand", then commit the file) so the count only goes down.');
});
