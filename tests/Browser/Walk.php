<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Auth;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Models\Registration;
use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Enums\Device;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| The walks' page lists (#754, #755)
|--------------------------------------------------------------------------
|
| Shared by the smoke test, the phone-size walk (`MobileWalkTest`) and the
| guard that no page goes untested (`tests/Feature/BrowserCoverageTest.php`),
| so all three see exactly the same pages in exactly the same order. Loaded
| once per process from `tests/Pest.php`, like the dry run's helpers.
|
| A target is what a walk opens: the route (or extra) it came from, the
| absolute URL under the seeded host, the group the phone gallery files it
| under, and the Inertia component the page answered with. The component is
| taken from the page's own JSON, the way an Inertia client reads it.
*/

/**
 * The Inertia component a response names, or null when it is no Inertia page.
 */
function walkComponentOf(string $html): ?string
{
    if (! preg_match('#<script data-page="app" type="application/json">(.*?)</script>#s', $html, $match)) {
        return null;
    }

    $page = json_decode(html_entity_decode($match[1], ENT_QUOTES), true);

    return is_array($page) && is_string($page['component'] ?? null) ? $page['component'] : null;
}

/**
 * Which part of the product a route belongs to, for the phone gallery: the
 * console, a screen a signed-out visitor can open, or one behind sign-in.
 */
function walkGroupOf(RoutingRoute $route): string
{
    if (dryRunIsConsoleRoute($route)) {
        return 'console';
    }

    foreach ($route->gatherMiddleware() as $middleware) {
        if (is_string($middleware) && ($middleware === 'auth' || str_starts_with($middleware, 'auth:'))) {
            return 'account';
        }
    }

    return 'public';
}

/**
 * The page behind `$url` as a target, or null when the app answers it with
 * anything but an Inertia page (a download, an export, a JSON poll, a
 * redirect): a route like that is `DryRunTest`'s to cover.
 *
 * @return array{group: string, name: string, url: string, component: string}|null
 */
function walkTarget(TestCase $test, ?User $actor, string $group, string $name, string $url): ?array
{
    $response = dryRunVisit($test, $actor, $url);

    if ($response->getStatusCode() !== 200 || ! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
        return null;
    }

    $component = walkComponentOf((string) $response->getContent());

    return $component === null ? null : ['group' => $group, 'name' => $name, 'url' => $url, 'component' => $component];
}

/**
 * Every operator console screen, for the seeded admin.
 *
 * @return list<array{group: string, name: string, url: string, component: string}>
 */
function walkConsoleTargets(TestCase $test): array
{
    $brand = Brand::query()->firstWhere('slug', 'sxlan');
    $admin = User::query()->firstWhere('email', 'admin@konventix.test');
    $targets = [];

    foreach (dryRunRoutes()->filter(dryRunIsConsoleRoute(...)) as $route) {
        /** @var RoutingRoute $route */
        $parameters = dryRunParameters($route, $brand);

        if ($parameters === null) {
            continue;
        }

        $url = dryRunUrl($route, [...$parameters, ...dryRunQueryDefaults($route)], 'admin.localhost');
        $target = walkTarget($test, $admin, 'console', (string) $route->getName(), $url);

        if ($target !== null) {
            $targets[] = $target;
        }
    }

    return $targets;
}

/**
 * The seeded member `DryRunTest` walks a brand's account screens as:
 * someone with a registration, so the order, ticket and seat pages have
 * something to show.
 */
function walkMember(Brand $brand): User
{
    return User::query()
        ->whereIn('id', BrandMembership::withoutBrandScope()->where('brand_id', $brand->getKey())->select('user_id'))
        ->whereIn('id', Registration::withoutBrandScope()->where('brand_id', $brand->getKey())->select('registrant_user_id'))
        ->orderBy('id')
        ->firstOrFail();
}

/**
 * Every public and account screen of a brand, for its seeded member.
 *
 * @return list<array{group: string, name: string, url: string, component: string}>
 */
function walkBrandTargets(TestCase $test, string $slug): array
{
    $brand = Brand::query()->firstWhere('slug', $slug);
    $host = $brand->domains()->value('host');
    $member = walkMember($brand);
    $targets = [];

    $routes = dryRunRoutes()
        ->reject(dryRunIsConsoleRoute(...))
        ->filter(fn (RoutingRoute $route): bool => dryRunIsReachableForBrand($route, $brand));

    foreach ($routes as $route) {
        $parameters = dryRunParameters($route, $brand, $member);

        if ($parameters === null) {
            continue;
        }

        $url = dryRunUrl($route, [...$parameters, ...dryRunQueryDefaults($route)], $host);
        $target = walkTarget($test, $member, walkGroupOf($route), (string) $route->getName(), $url);

        if ($target !== null) {
            $targets[] = $target;
        }
    }

    return $targets;
}

/**
 * The screens no route-table walk reaches (#755), each with what it takes to
 * get there. A route like these answers only to a state the seed does not
 * leave about: a signed-out visitor, an account half way through signing in,
 * an order waiting to be paid, a link that has expired, a refusal.
 *
 * `prepare` runs just before the page is opened, inside the walking test's
 * own database transaction, and answers where to go and as whom (`actor`
 * null is a signed-out visitor). `drive` is for a page the browser has to
 * click its way to (a login that ends at the second factor, a cart that goes
 * on to the confirmation); the walks run it before looking at the page.
 * The order of the list is the order of the walk, and it matters where a
 * step leaves something behind that a later one must not see (a required
 * policy redirects every page after it).
 *
 * `component` is what the page must answer with, checked in the browser
 * after `drive` ran: a definition that drifts from the app fails the walk.
 * `tests/Feature/BrowserCoverageTest.php` reads this list without running
 * `prepare`, so declaring a component here is what puts it on the covered
 * side of the guard.
 *
 * @return list<array{name: string, group: string, component: string, prepare: Closure(TestCase, Brand): array{host: string, path: string, actor: ?User, drive?: Closure(AwaitableWebpage): void}}>
 */
function walkExtraPages(): array
{
    return require __DIR__.'/WalkExtras.php';
}

/**
 * Signs the in-process application in as `$user`, or out: the browser's
 * requests are answered inside the test, so whoever the test acts as is who
 * the page sees (`actingAs()` in the other flows).
 */
function walkActAs(TestCase $test, ?User $user): void
{
    if ($user === null) {
        Auth::forgetGuards();

        return;
    }

    $test->actingAs($user);
}

/*
|--------------------------------------------------------------------------
| The phone walk's measuring and report (#755)
|--------------------------------------------------------------------------
*/

/**
 * The screen of the phone walk: a current iPhone, 390 x 844 points.
 */
function walkPhone(): Device
{
    return Device::IPHONE_15;
}

/**
 * What the page looks like on a phone, measured in the page itself: whether
 * the document scrolls sideways, which elements stick out when it does, and
 * whether the main landmark is there and has a body.
 *
 * An element inside a box that scrolls or clips by itself (`overflow-x` other
 * than `visible`) cannot widen the document and is not counted, nor is
 * anything fixed to the screen. Of the rest, the ones reported are where the
 * overflow starts: wider than the viewport while their parent still fits, the
 * element to fix rather than its ancestors that merely grew with it.
 */
function walkMeasureScript(): string
{
    return <<<'JS'
        (() => {
            const doc = document.documentElement;
            const viewport = doc.clientWidth;
            const scrollWidth = Math.max(doc.scrollWidth, document.body ? document.body.scrollWidth : 0);
            const slack = 1;

            // Fixed to the screen, so it cannot widen the document; with
            // `fixedOnly` unset an ancestor box that scrolls or clips counts too.
            const fixedOrClipped = (el, fixedOnly) => {
                for (let node = el; node && node !== document.body && node !== doc; node = node.parentElement) {
                    const style = getComputedStyle(node);
                    if (style.position === 'fixed') return true;
                    if (!fixedOnly && node !== el && style.overflowX !== 'visible') return true;
                }
                return false;
            };

            const describe = (el) => {
                let selector = el.tagName.toLowerCase();
                if (el.id) selector += '#' + el.id;
                const classes = (typeof el.className === 'string' ? el.className : '').split(/\s+/).filter(Boolean);
                if (classes.length) selector += '.' + classes.slice(0, 3).join('.');
                const text = (el.innerText || el.getAttribute('aria-label') || '').replace(/\s+/g, ' ').trim().slice(0, 50);
                return { tag: el.tagName.toLowerCase(), selector, text };
            };

            // The nearest ancestor that scrolls or clips by itself.
            const boxOf = (el) => {
                for (let node = el.parentElement; node; node = node.parentElement) {
                    if (getComputedStyle(node).overflowX !== 'visible') return node;
                    if (node === doc) break;
                }
                return null;
            };

            const culprits = [];
            const documentScrolls = scrollWidth > viewport + slack;
            for (const el of document.body.querySelectorAll('*')) {
                const rect = el.getBoundingClientRect();
                if (rect.width === 0 || rect.height === 0 || rect.right <= viewport + slack) continue;
                if (getComputedStyle(el).display === 'none') continue;
                const parent = el.parentElement;
                const box = boxOf(el);
                if (box !== null && box !== doc && box !== document.body) {
                    // Inside a box of its own: fine when the box scrolls; cut
                    // off when it clips, but only a clip as wide as the page
                    // counts (a truncated label is meant to be cut).
                    const style = getComputedStyle(box);
                    const boxRect = box.getBoundingClientRect();
                    const boxRight = boxRect.left + box.clientLeft + box.clientWidth;
                    if (style.overflowX === 'auto' || style.overflowX === 'scroll' || boxRect.width < viewport - slack) continue;
                    if (rect.right <= boxRight + slack || fixedOrClipped(el, true)) continue;
                    const parentRight = parent.getBoundingClientRect().right;
                    if (parent !== box && parentRight > boxRight + slack) continue;
                    culprits.push({ ...describe(el), kind: 'clipped', right: Math.round(rect.right), width: Math.round(rect.width) });
                    continue;
                }
                if (!documentScrolls || fixedOrClipped(el, false)) continue;
                const parentRight = parent && parent !== document.body && parent !== doc ? parent.getBoundingClientRect().right : 0;
                if (parentRight > viewport + slack) continue;
                culprits.push({ ...describe(el), kind: 'overflow', right: Math.round(rect.right), width: Math.round(rect.width) });
            }
            culprits.sort((a, b) => b.right - a.right);

            const main = document.querySelector('#main-content, main, [role="main"]');
            const mainRect = main ? main.getBoundingClientRect() : null;
            const mainStyle = main ? getComputedStyle(main) : null;
            const page = document.querySelector('script[data-page="app"]');
            let component = null;
            try { component = JSON.parse(page.textContent).component; } catch (e) {}

            return {
                viewport,
                scrollWidth,
                overflowBy: Math.max(0, scrollWidth - viewport),
                culprits: culprits.slice(0, 6),
                culpritCount: culprits.length,
                clippedCount: culprits.filter((c) => c.kind === 'clipped').length,
                main: main === null ? null : {
                    selector: describe(main).selector,
                    height: Math.round(mainRect.height),
                    visible: mainRect.height > 0 && mainStyle.display !== 'none' && mainStyle.visibility !== 'hidden',
                    textLength: (main.innerText || '').trim().length,
                },
                component,
                title: document.title,
            };
        })()
        JS;
}

/**
 * Where the walk keeps what it collected, in the order it was collected.
 *
 * @return ArrayObject<int, array<string, mixed>>
 */
function walkRows(): ArrayObject
{
    static $rows = new ArrayObject;

    return $rows;
}

/**
 * Opens one target at phone size, measures it and takes its screenshot, and
 * adds the result to the walk's rows. Never fails on what it finds: the
 * report is the result. A page that cannot be opened at all throws, which is
 * the walk breaking.
 *
 * @param  array{group: string, name: string, url: string, component?: string}  $target  `url` already points at the in-process server
 * @param  (Closure(AwaitableWebpage): void)|null  $drive
 * @return array<string, mixed>
 */
function walkVisitPhone(array $target, ?Closure $drive = null): array
{
    $page = browserOpen($target['url'], $context, walkPhone(), ['deviceScaleFactor' => 1]);
    $page->waitForEvent('networkidle');

    if ($drive !== null) {
        $drive($page);
        $page->waitForEvent('networkidle');
    }

    // A page that fills its main landmark after the first idle (blocks that
    // arrive late) would read as empty: give it up to three seconds to show
    // some text before measuring. A page that is empty for good just waits.
    for ($attempt = 0; $attempt < 15; $attempt++) {
        $hasText = (bool) $page->page()->evaluate('(() => { const m = document.querySelector(\'#main-content, main, [role="main"]\'); return m === null || (m.innerText || \'\').trim().length > 0; })()');

        if ($hasText) {
            break;
        }

        usleep(200_000);
    }

    /** @var array<string, mixed> $measured */
    $measured = (array) $page->page()->evaluate(walkMeasureScript());

    $number = str_pad((string) (count(walkRows()) + 1), 3, '0', STR_PAD_LEFT);
    $file = $number.'-'.trim((string) preg_replace('/[^a-z0-9._-]+/i', '-', $target['group'].'-'.$target['name']), '-').'.png';
    $directory = base_path('tests/Browser/Screenshots/mobile');
    is_dir($directory) || mkdir($directory, 0755, true);
    $page->page()->screenshot(true, 'mobile/'.$file);

    $problems = browserCollectProblems($page);
    $context->close();

    $row = [
        'number' => $number,
        'group' => $target['group'],
        'name' => $target['name'],
        'url' => $target['url'],
        // A page the browser clicked its way to is still the first document
        // as far as its own JSON goes, so the declared name stands for it.
        'component' => $drive === null ? ($measured['component'] ?? null) : ($target['component'] ?? null),
        'expectedComponent' => $target['component'] ?? null,
        'screenshot' => 'mobile/'.$file,
        'viewport' => $measured['viewport'],
        'scrollWidth' => $measured['scrollWidth'],
        'overflowBy' => $measured['overflowBy'],
        'culprits' => $measured['culprits'],
        'culpritCount' => $measured['culpritCount'],
        'clippedCount' => $measured['clippedCount'],
        'main' => $measured['main'],
        'problems' => $problems,
    ];

    walkRows()[] = $row;

    return $row;
}

/**
 * How soon a phone page matters, for ordering the findings: the door, the
 * checkout and the seat pages first (people use them standing in a queue, one
 * handed), then everything else public, then the console.
 */
function walkPriorityOf(array $row): int
{
    $haystack = strtolower($row['name'].' '.parse_url((string) $row['url'], PHP_URL_PATH));

    foreach (['entrance', 'check-in', 'checkin', 'door', 'admission', 'claim', 'ticket', 'cart', 'pay', 'checkout', 'shop', 'order', 'waiting-room', 'invoice', 'seat', 'row'] as $needle) {
        if (str_contains($haystack, $needle)) {
            return 0;
        }
    }

    return $row['group'] === 'console' ? 2 : 1;
}

/**
 * The findings of a row: what is wrong on a phone, one sentence each, keyed by
 * the kind the accepted baseline names them with (`scrolls`, `clipped`,
 * `no-main`, `main-hidden`, `main-empty`).
 *
 * @param  array<string, mixed>  $row
 * @return array<string, string>
 */
function walkFindingsOf(array $row): array
{
    $findings = [];

    if ($row['overflowBy'] > 0) {
        $findings['scrolls'] = "the page scrolls sideways: {$row['scrollWidth']} px wide in a {$row['viewport']} px viewport";
    }

    if ($row['clippedCount'] > 0) {
        $findings['clipped'] = "content is cut off, not scrolled: {$row['clippedCount']} element(s) reach past the edge of a full-width box with overflow hidden";
    }

    if ($row['main'] === null) {
        $findings['no-main'] = 'no main landmark (no #main-content, <main> or role="main")';
    } elseif (! $row['main']['visible']) {
        $findings['main-hidden'] = 'the main landmark has no height or is hidden';
    } elseif ($row['main']['textLength'] === 0) {
        $findings['main-empty'] = 'the main landmark shows no text';
    }

    return $findings;
}

/**
 * The findings a person has looked at and accepted: page name and kind, with
 * the reason, from `tests/Baselines/mobile-walk-accepted.txt` (#756).
 *
 * @return array<string, string> "name<TAB>kind" => reason
 */
function walkAcceptedFindings(): array
{
    $accepted = [];

    foreach (file(base_path('tests/Baselines/mobile-walk-accepted.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (str_starts_with($line, '#')) {
            continue;
        }

        [$name, $kind, $reason] = array_pad(explode("\t", $line, 3), 3, '');
        $accepted[$name."\t".$kind] = trim($reason);
    }

    return $accepted;
}

/**
 * What the walk found that is not accepted, and what is accepted that it no
 * longer finds (a stale line is a fix nobody noticed, so it fails too).
 *
 * @param  iterable<array<string, mixed>>  $rows
 * @return array{new: list<string>, stale: list<string>}
 */
function walkUnacceptedFindings(iterable $rows): array
{
    $accepted = walkAcceptedFindings();
    $seen = [];
    $new = [];

    foreach ($rows as $row) {
        foreach (array_keys(walkFindingsOf($row)) as $kind) {
            $key = $row['name']."\t".$kind;
            $seen[$key] = true;

            if (! array_key_exists($key, $accepted)) {
                $new[] = "{$row['name']} ({$row['url']}): {$kind}";
            }
        }
    }

    return ['new' => $new, 'stale' => array_map(fn (string $key): string => str_replace("\t", ': ', $key), array_keys(array_diff_key($accepted, $seen)))];
}

/**
 * Writes `report.json` and the gallery next to the screenshots. Called when
 * the walk file is done, whatever it found, so a walk that broke half way
 * still leaves what it had.
 */
function walkWriteReport(): void
{
    $directory = base_path('tests/Browser/Screenshots/mobile');
    is_dir($directory) || mkdir($directory, 0755, true);

    $rows = [];

    foreach (walkRows() as $row) {
        $row['findings'] = walkFindingsOf($row);
        $row['priority'] = walkPriorityOf($row);
        $rows[] = $row;
    }

    $found = array_values(array_filter($rows, fn (array $row): bool => $row['findings'] !== []));
    usort($found, fn (array $a, array $b): int => [$a['priority'], -$a['overflowBy'], -$a['clippedCount'], $a['number']] <=> [$b['priority'], -$b['overflowBy'], -$b['clippedCount'], $b['number']]);

    file_put_contents($directory.'/report.json', json_encode([
        'viewport' => ['width' => 390, 'height' => 844, 'device' => 'iPhone 15'],
        'pages' => count($rows),
        'withFindings' => count($found),
        'overflowing' => count(array_filter($rows, fn (array $row): bool => $row['overflowBy'] > 0)),
        'clipped' => count(array_filter($rows, fn (array $row): bool => $row['clippedCount'] > 0)),
        'findings' => $found,
        'pagesWalked' => $rows,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    file_put_contents($directory.'/index.html', walkGalleryHtml($rows, $found));
}

/**
 * The gallery: one self-contained page (its only other files are the
 * screenshots next to it), the findings first, then every page's picture
 * under its group.
 *
 * @param  list<array<string, mixed>>  $rows
 * @param  list<array<string, mixed>>  $found
 */
function walkGalleryHtml(array $rows, array $found): string
{
    $e = fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $priorities = [0 => 'Door, checkout and seat pages', 1 => 'Public and account pages', 2 => 'Console pages'];

    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Konventix on a phone (390 x 844)</title>'
        .'<meta name="viewport" content="width=device-width, initial-scale=1"><style>'
        .'body{font:14px/1.45 system-ui,sans-serif;margin:0;padding:1.5rem;background:#f6f6f7;color:#18181b}'
        .'h1{font-size:1.4rem}h2{font-size:1.1rem;margin-top:2.2rem}h3{font-size:.95rem;margin:1.4rem 0 .4rem}'
        .'table{border-collapse:collapse;width:100%;background:#fff}td,th{border:1px solid #d4d4d8;padding:.35rem .5rem;text-align:left;vertical-align:top}'
        .'code{font:12px ui-monospace,monospace;background:#f1f1f3;padding:0 .2rem}.grid{display:flex;flex-wrap:wrap;gap:1rem;align-items:flex-start}'
        .'figure{margin:0;width:230px;background:#fff;border:1px solid #d4d4d8;padding:.5rem;border-radius:.4rem}'
        .'figure.bad{border-color:#b91c1c}figure img{width:100%;height:auto;max-height:520px;object-fit:cover;object-position:top;display:block;background:#e4e4e7}'
        .'figcaption{margin-top:.4rem;font-size:12px;word-break:break-all}.tag{color:#b91c1c;font-weight:600}.muted{color:#52525b}'
        .'a{color:#1d4ed8}</style></head><body>';

    $html .= '<h1>Konventix on a phone (390 x 844, iPhone 15)</h1>';
    $html .= '<p>'.count($rows).' pages, '.count($found).' with findings. A page with a table in its own scroll box is fine; '
        .'only what widens the document counts. Screenshots are full-page, at one pixel per point.</p>';

    $html .= '<h2>Findings</h2>';

    if ($found === []) {
        $html .= '<p>None.</p>';
    }

    foreach ($priorities as $priority => $title) {
        $group = array_values(array_filter($found, fn (array $row): bool => $row['priority'] === $priority));

        if ($group === []) {
            continue;
        }

        $html .= '<h3>'.$e($title).'</h3><table><tr><th>Page</th><th>URL</th><th>What</th><th>Elements that stick out (right edge, width)</th></tr>';

        foreach ($group as $row) {
            $culprits = array_map(
                fn (array $c): string => '<code>'.$e($c['selector']).'</code> '.($c['kind'] === 'clipped' ? '(cut off) ' : '').($c['text'] !== '' ? '"'.$e($c['text']).'" ' : '').$e("right {$c['right']} px, {$c['width']} px wide"),
                $row['culprits'],
            );
            $html .= '<tr><td><a href="#p'.$e($row['number']).'">'.$e($row['name']).'</a><br><span class="muted">'.$e($row['group']).'</span></td>'
                .'<td><code>'.$e($row['url']).'</code></td><td>'.implode('<br>', array_map($e, $row['findings'])).'</td>'
                .'<td>'.implode('<br>', $culprits).($row['culpritCount'] > count($culprits) ? '<br><span class="muted">and '.($row['culpritCount'] - count($culprits)).' more</span>' : '').'</td></tr>';
        }

        $html .= '</table>';
    }

    foreach (['console' => 'Console', 'public' => 'Public', 'account' => 'Account'] as $key => $title) {
        $group = array_values(array_filter($rows, fn (array $row): bool => $row['group'] === $key));

        $html .= '<h2>'.$e($title).' ('.count($group).')</h2><div class="grid">';

        foreach ($group as $row) {
            $html .= '<figure id="p'.$e($row['number']).'" class="'.($row['findings'] === [] ? '' : 'bad').'">'
                .'<a href="'.$e(basename($row['screenshot'])).'"><img loading="lazy" src="'.$e(basename($row['screenshot'])).'" alt="'.$e($row['name']).' on a phone"></a>'
                .'<figcaption><strong>'.$e($row['name']).'</strong>'
                .($row['findings'] === [] ? '' : ' <span class="tag">'.count($row['findings']).' finding(s)</span>')
                .'<br><code>'.$e($row['url']).'</code></figcaption></figure>';
        }

        $html .= '</div>';
    }

    return $html.'</body></html>';
}

/**
 * Runs an extra definition's `prepare` under the brand. The requests the
 * browser makes between two definitions reset the ambient brand, as they do
 * in production, so each one is set up on a fresh context. A failure says
 * which definition it was.
 *
 * @param  array{name: string, prepare: Closure}  $definition
 * @return array{host: string, path: string, actor: ?User, drive?: Closure}
 */
function walkPrepare(TestCase $test, array $definition, Brand $brand): array
{
    app(BrandContext::class)->set($brand);

    try {
        return $definition['prepare']($test, $brand);
    } catch (Throwable $exception) {
        throw new RuntimeException("{$definition['name']}: ".$exception->getMessage(), previous: $exception);
    }
}
