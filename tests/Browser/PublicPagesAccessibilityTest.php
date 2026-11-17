<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Pest\Browser\Api\AwaitableWebpage;
use Tests\TestCase;

/**
 * The machine-checkable half of the screen-reader pass over the public pages
 * (#19): landing, event, registration, shop, checkout and account, as a guest
 * and as the seeded member. A person with NVDA or VoiceOver still has to
 * listen (`docs/accessibility/2026-11-screen-reader-pass.md` says what for);
 * this makes sure that pass finds only what a machine cannot.
 *
 * Every page is scanned with axe-core. A serious or critical finding fails the
 * test and names the page, the rule and the elements; moderate and minor ones
 * are collected, not asserted (set `A11Y_REPORT` to a file path to get all of
 * them as JSON). On top of axe, the basics a screen reader depends on and axe
 * only partly covers: one `h1`, a `main` landmark, the skip link first in the
 * tab order (on every page with a navigation), a page title no other page shares, and accessible names on every
 * button and link.
 */
beforeEach(function (): void {
    Storage::fake((string) config('filesystems.media_disk', 'media'));

    dryRunSeed($this);
    config(['inertia.ssr.console' => false]);
});

/**
 * Runs axe on the open page and reads the screen-reader basics, in one go.
 *
 * @return array{title: string, h1: int, main: int, skipLink: bool, hasNav: bool, unnamed: list<string>, violations: list<array{id: string, impact: string, count: int, targets: list<string>}>}
 */
function a11yScan(AwaitableWebpage $page): array
{
    // The shell is there before Vue has drawn the page; under load the scan
    // caught it empty (no main, no h1, the bare brand title). A page that
    // never gets a main landmark still fails, on the count below.
    $page->page()->waitForFunction('document.readyState === "complete"');

    try {
        $page->page()->waitForSelector('main, [role="main"]', ['timeout' => 15_000, 'state' => 'attached']);
    } catch (Throwable) {
        // Reported by the main-landmark check.
    }

    $json = $page->page()->evaluate(<<<'JS'
        async () => {
            // Scan the settled page: a button enabled on mount fades in from
            // half opacity, and a scan inside that fade read white on a
            // half-transparent primary as 3.05:1 (main pipeline 4635).
            const settle = document.createElement('style');
            settle.textContent = '*, *::before, *::after { transition: none !important; animation: none !important; }';
            document.head.appendChild(settle);
            await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            const result = await window.axe.run();
            const first = [...document.querySelectorAll('a[href], button, input, select, textarea, [tabindex]')]
                .find((el) => el.tabIndex >= 0 && !el.disabled && el.getClientRects().length > 0 || (el.classList.contains('sr-only') && el.tabIndex >= 0));
            // A <label for> names a control too (the consent checkbox is a
            // button the label points at); without it the check called that
            // checkbox unnamed whenever the picked type asked for consent.
            const labelledBy = (el) => (el.getAttribute('aria-labelledby') || '').split(/\s+/).filter(Boolean).map((id) => document.getElementById(id)?.textContent || '').join(' ');
            const labels = (el) => [...(el.labels || [])].map((label) => label.textContent || '').join(' ');
            const nameOf = (el) => (el.getAttribute('aria-label') || labelledBy(el).trim() || labels(el).trim() || el.textContent || el.getAttribute('title') || el.querySelector('img[alt]')?.getAttribute('alt') || '').trim();
            return JSON.stringify({
                title: document.title,
                h1: document.querySelectorAll('h1').length,
                main: document.querySelectorAll('main, [role="main"]').length,
                hasNav: document.querySelector('nav') !== null,
                skipLink: !!first && first.tagName === 'A' && first.getAttribute('href') === '#main-content',
                unnamed: [...document.querySelectorAll('button, a[href], [role="button"], [role="link"]')]
                    .filter((el) => el.getClientRects().length > 0 && nameOf(el) === '')
                    .map((el) => el.outerHTML.slice(0, 120)),
                violations: result.violations.map((v) => ({
                    id: v.id,
                    impact: v.impact,
                    count: v.nodes.length,
                    targets: v.nodes.slice(0, 3).map((n) => n.target.join(' ') + ' <' + n.html.slice(0, 110) + '> ' + (n.any[0]?.message || n.all[0]?.message || '')),
                })),
            });
        }
        JS);

    return json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
}

/**
 * Opens each page, scans it and returns the findings keyed by page name.
 *
 * @param  list<array{name: string, url?: string, definition?: array<string, mixed>, actor?: ?User, drive?: Closure(AwaitableWebpage): void}>  $pages
 * @return array<string, array<string, mixed>>
 */
function a11yScanAll(TestCase $test, array $pages): array
{
    $results = [];

    foreach ($pages as $page) {
        $context = null;
        $stage = 'prepare';
        try {
            // An extra page is made just before it is opened, as the walk
            // does (a later page must not see what an earlier one left), and
            // names who it is for: nobody, or the payer it made.
            if (isset($page['definition'])) {
                $prepared = walkPrepare($test, $page['definition'], Brand::query()->firstWhere('slug', 'sxlan'));
                $page = [
                    ...$page,
                    'url' => browserUrl($prepared['path'], $prepared['host']),
                    'actor' => $prepared['actor'],
                    ...(isset($prepared['drive']) ? ['drive' => $prepared['drive']] : []),
                ];
                walkActAs($test, $page['actor']);
            }

            $stage = 'open';
            $opened = browserOpen($page['url'], $context);
            $opened->waitForEvent('networkidle');

            if (isset($page['drive'])) {
                $stage = 'drive';
                $page['drive']($opened);
                $stage = 'idle after drive';
                $opened->waitForEvent('networkidle');
            }

            $stage = 'scan';

            $results[$page['name']] = a11yScan($opened);
        } catch (Throwable $exception) {
            throw new RuntimeException("{$page['name']} ({$stage}): ".$exception->getMessage(), previous: $exception);
        } finally {
            $context?->close();
        }
    }

    return $results;
}

/**
 * Fails with a readable list when a page breaks one of the rules, and adds
 * the page's findings to the `A11Y_REPORT` file when one is asked for.
 *
 * @param  array<string, array<string, mixed>>  $results
 */
function a11yAssert(array $results, string $audience): void
{
    if (($report = getenv('A11Y_REPORT')) !== false && $report !== '') {
        file_put_contents($report, json_encode([$audience => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL, FILE_APPEND);
    }

    $problems = [];
    $titles = [];

    foreach ($results as $name => $scan) {
        foreach ($scan['violations'] as $violation) {
            if (in_array($violation['impact'], ['serious', 'critical'], true)) {
                $problems[] = "{$name}: axe {$violation['impact']} {$violation['id']} ({$violation['count']}x) at ".implode(' | ', $violation['targets']);
            }
        }

        $scan['h1'] === 1 || $problems[] = "{$name}: {$scan['h1']} h1 elements, expected exactly one";
        $scan['main'] === 1 || $problems[] = "{$name}: {$scan['main']} main landmarks, expected exactly one";
        (! $scan['hasNav'] || $scan['skipLink']) || $problems[] = "{$name}: the skip link is not the first stop in the tab order";
        trim($scan['title']) !== '' || $problems[] = "{$name}: the page has no title";
        $scan['unnamed'] === [] || $problems[] = "{$name}: unnamed controls ".implode(' | ', $scan['unnamed']);

        $titles[$scan['title']][] = $name;
    }

    foreach ($titles as $title => $names) {
        count($names) === 1 || $problems[] = 'pages share the title "'.$title.'": '.implode(', ', $names);
    }

    expect($problems)->toBe([]);
}

/**
 * Looks the walk's targets up by route name, as the seeded member would open
 * them, and adds the extra pages (`walkExtraPages()`) the route table does not
 * reach. Returns the pages in the given order.
 *
 * @param  list<string>  $routes
 * @param  list<string>  $extras
 * @return list<array{name: string, url?: string, definition?: array<string, mixed>}>
 */
function a11yPages(TestCase $test, string $slug, array $routes, array $extras): array
{
    // Not for extras alone: looking the targets up seeds a member and a
    // cart state that makes a driven checkout step miss its button.
    $targets = $routes === [] ? collect() : collect(walkBrandTargets($test, $slug))->keyBy('name');
    $pages = [];

    foreach ($routes as $route) {
        $target = $targets->get($route);
        expect($target)->not->toBeNull("route {$route} is not a page the walk reaches");
        $pages[] = ['name' => $route, 'url' => browserUrlFrom($target['url'])];
    }

    foreach ($extras as $extra) {
        $definition = collect(walkExtraPages())->firstWhere('name', $extra);
        expect($definition)->not->toBeNull("extra page {$extra} is not defined");
        $pages[] = ['name' => $extra, 'definition' => $definition];
    }

    return $pages;
}

it('has no serious accessibility finding on the pages a signed-out visitor sees', function (): void {
    walkActAs($this, null);

    // The extras' actors are all null here: sign-in, register, forgot
    // password and the landing page are the signed-out screens.
    $pages = a11yPages($this, 'sxlan', ['event.index', 'event.show', 'commerce.shop.index', 'commerce.shop.show', 'faq.index', 'content.index'], ['welcome', 'sign in', 'register', 'forgot password']);

    walkActAs($this, null);

    a11yAssert(a11yScanAll($this, $pages), 'guest');
});

it('has no serious accessibility finding on the pages a signed-in member sees', function (): void {
    $member = walkMember(Brand::query()->firstWhere('slug', 'sxlan'));
    walkActAs($this, $member);

    $pages = a11yPages($this, 'sxlan', [
        'registration.show', 'commerce.cart.show', 'commerce.mine.index', 'commerce.mine.show',
        'registration.mine.index', 'registration.mine.show', 'admission.tickets.mine', 'resources.seating.pick',
        'settings.index', 'profile.edit', 'security.edit', 'notifications.index', 'support.requests.mine.index',
    ], []);

    walkActAs($this, $member);

    a11yAssert(a11yScanAll($this, $pages), 'member');
});

// One test per page: a second driven step in one test times out on its
// "Continue" press (the walk's own tests are one page per test as well).
it('has no serious accessibility finding on the checkout page: {0}', function (string $extra): void {
    // Each page names its own payer.
    $pages = a11yPages($this, 'sxlan', [], [$extra]);

    a11yAssert(a11yScanAll($this, $pages), 'checkout');
})->with(['pay a registration, step one', 'pay an order, step one', 'pay a registration, step two', 'cart, step two', 'consent required']);

it('announces a rejected form through the field that is wrong', function (): void {
    walkActAs($this, null);

    $page = browserOpen(browserUrl('/login', (string) Brand::query()->firstWhere('slug', 'sxlan')->domains()->value('host')), $context);
    $page->waitForEvent('networkidle');

    // `required` keeps an empty form from being sent, so send a wrong one.
    $page->fill('email', 'nobody@example.test')->fill('password', 'not-the-password');
    browserPress($page, 'Log in');
    $page->page()->waitForSelector('[aria-invalid="true"]', ['timeout' => 10_000]);

    // Whatever field the server rejects must say so to a screen reader:
    // `aria-invalid` plus an `aria-describedby` that points at text, or an
    // alert/live region that carries the message.
    $announced = $page->page()->evaluate(<<<'JS'
        (() => {
            const invalid = [...document.querySelectorAll('[aria-invalid="true"]')];
            const described = invalid.filter((el) => (el.getAttribute('aria-describedby') || '').split(' ')
                .some((id) => (document.getElementById(id)?.textContent || '').trim() !== ''));
            const live = [...document.querySelectorAll('[role="alert"], [aria-live="assertive"], [aria-live="polite"]')]
                .some((el) => (el.textContent || '').trim() !== '');
            return { invalid: invalid.length, described: described.length, live };
        })()
        JS);
    $context->close();

    expect($announced['invalid'])->toBeGreaterThan(0)
        ->and($announced['described'] > 0 || $announced['live'])->toBeTrue();
});
