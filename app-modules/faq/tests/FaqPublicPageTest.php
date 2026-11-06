<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Faq\Actions\UpdateFaqEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('faq', $this->brand);
});

function faqPublicFixture(): array
{
    $category = faqCategory(['title' => 'Tickets', 'slug' => 'tickets', 'position' => 0, 'published_at' => now()]);
    $open = faqEntry($category, ['question' => 'Gibt es Parkplätze?', 'slug' => 'parkplaetze', 'answer' => 'Ja, **100** Stück.', 'position' => 0, 'published_at' => now()]);
    $members = faqEntry($category, ['question' => 'ZEBRAGEHEIM Frage', 'slug' => 'intern', 'answer' => 'ZEBRAGEHEIM Antwort', 'visibility' => 'members', 'position' => 1, 'published_at' => now()]);
    $draft = faqEntry($category, ['question' => 'Entwurfsfrage', 'slug' => 'entwurf', 'answer' => 'KUDUGEHEIM', 'position' => 2]);

    return [$category, $open, $members, $draft];
}

it('answers 404 for /help and /faq while the module is off for the brand', function (): void {
    Feature::for($this->brand)->deactivate(app(ModuleGate::class)->featureName('faq'));
    faqPublicFixture();

    $this->get('/help')->assertNotFound();
    $this->get('/faq')->assertNotFound();
    $this->get('/help/faq')->assertNotFound();
});

it('lists published categories and entries in position order with anchors', function (): void {
    faqPublicFixture();
    $second = faqCategory(['title' => 'Zweite', 'slug' => 'zweite', 'position' => 1, 'published_at' => now()]);
    faqEntry($second, ['question' => 'Z?', 'slug' => 'z', 'published_at' => now()]);

    $this->get('/help')->assertOk()->assertInertia(fn ($page) => $page
        ->component('faq/Index')
        ->where('categories', fn ($categories) => collect($categories)->pluck('slug')->all() === ['tickets', 'zweite'])
        ->where('categories.0.entries.0.slug', 'parkplaetze')
        ->where('categories.0.entries.0.answerHtml', fn (string $html) => str_contains($html, '<strong>100</strong>'))
        ->etc());
});

it('keeps drafts and members entries out of the props, the HTML and the search for a guest', function (): void {
    faqPublicFixture();

    $this->get('/help')->assertOk()
        ->assertDontSee('ZEBRAGEHEIM')->assertDontSee('KUDUGEHEIM')->assertDontSee('Entwurfsfrage');

    // A search echoes its own term (the `query` prop, the box), so the leak
    // check for a search is the result list, not the term's absence.
    foreach (['ZEBRAGEHEIM', 'KUDUGEHEIM', 'Entwurfsfrage'] as $term) {
        $this->get('/help?q='.$term)->assertOk()
            ->assertInertia(fn ($page) => $page->where('categories', []))
            ->assertDontSee('ZEBRAGEHEIM Frage')->assertDontSee('ZEBRAGEHEIM Antwort');
    }
});

it('shows members entries to a signed-in person but never drafts', function (): void {
    faqPublicFixture();

    $this->actingAs(User::factory()->create())->get('/help')->assertOk()
        ->assertSee('ZEBRAGEHEIM Frage')->assertDontSee('KUDUGEHEIM');
});

it('hides a category without a visible entry and every entry of a draft category', function (): void {
    $onlyMembers = faqCategory(['slug' => 'intern-only', 'title' => 'Nur intern', 'published_at' => now()]);
    faqEntry($onlyMembers, ['visibility' => 'members', 'published_at' => now()]);
    $draftCategory = faqCategory(['slug' => 'entwurf-kat', 'title' => 'Kategorie im Entwurf']);
    faqEntry($draftCategory, ['question' => 'In Entwurfskategorie', 'published_at' => now()]);

    $this->get('/help')->assertOk()->assertInertia(fn ($page) => $page->where('categories', []));
});

it('searches question and answer, escapes % and _, and caps the term', function (): void {
    [$category] = faqPublicFixture();
    faqEntry($category, ['question' => '100% sicher?', 'slug' => 'prozent', 'answer' => 'ja_nein', 'published_at' => now(), 'position' => 5]);

    $slugs = function (string $q): array {
        $found = [];
        $this->get('/help?q='.urlencode($q))->assertOk()->assertInertia(function ($page) use (&$found): void {
            $found = collect($page->toArray()['props']['categories'])->flatMap(fn (array $c) => collect($c['entries'])->pluck('slug'))->all();
        });

        return $found;
    };

    expect($slugs('Parkplätze'))->toBe(['parkplaetze'])      // question
        ->and($slugs('Stück'))->toBe(['parkplaetze'])          // answer
        ->and($slugs('100%'))->toBe(['prozent'])               // % is literal
        ->and($slugs('%'))->toBe(['prozent'])                  // a bare % does not match everything
        ->and($slugs('ja_n'))->toBe(['prozent'])               // _ is literal
        ->and($slugs('j_'))->toBe([])                          // ... and not "any one character"
        ->and($slugs(str_repeat('a', 500)))->toBe([]);         // capped, no error
});

it('redirects the legacy shapes to the anchored page', function (): void {
    $this->get('/faq')->assertStatus(301)->assertRedirect('/help');
    $this->get('/help/faq')->assertStatus(301)->assertRedirect('/help#faq');
    // Eventula had no entry URL of its own (only /help#nice_name anchors): nothing to redirect.
    $this->get('/help/faq/wie-melde-ich-mich-an')->assertNotFound();
});

it('never serves a members view from the guest page cache, nor caches one', function (): void {
    config([
        'cache.stores.page-cache-test' => ['driver' => 'array', 'serialize' => true],
        'cache.brand_store' => 'page-cache-test',
        'platform.page_cache.enabled' => true,
        'security.csp.mode' => 'enforce',
    ]);
    app()->forgetScopedInstances();
    $this->withBrand($this->brand);
    $next = function (): void {
        app()->forgetScopedInstances();
        Feature::flushCache();
    };
    $cookie = Str::slug((string) config('app.name'), '_').'_'.$this->brand->slug.'_session';
    faqPublicFixture();

    // A member carries the brand's session cookie: no cache read, no cache write.
    $this->withUnencryptedCookie($cookie, 'x')->actingAs(User::factory()->create())->get('/help')
        ->assertOk()->assertHeaderMissing('X-Page-Cache')->assertSee('ZEBRAGEHEIM Frage');

    $next();
    auth()->forgetGuards();
    $this->unencryptedCookies = []; // the member's cookie must not follow the visitor
    $this->get('/help')->assertOk()->assertHeader('X-Page-Cache', 'miss')->assertDontSee('ZEBRAGEHEIM');

    $next();
    $this->get('/help')->assertOk()->assertHeader('X-Page-Cache', 'hit')->assertDontSee('ZEBRAGEHEIM');
});

it('does not cache a search and drops the cached page after an edit', function (): void {
    config([
        'cache.stores.page-cache-test' => ['driver' => 'array', 'serialize' => true],
        'cache.brand_store' => 'page-cache-test',
        'platform.page_cache.enabled' => true,
        'security.csp.mode' => 'enforce',
    ]);
    app()->forgetScopedInstances();
    $this->withBrand($this->brand);
    [, $open] = faqPublicFixture();

    $this->get('/help?q=Park')->assertOk()->assertHeaderMissing('X-Page-Cache');

    app()->forgetScopedInstances();
    $this->get('/help')->assertHeader('X-Page-Cache', 'miss');
    app()->forgetScopedInstances();
    $this->get('/help')->assertHeader('X-Page-Cache', 'hit');

    $this->withBrand($this->brand);
    faqSystem()->dispatch(UpdateFaqEntry::class, $open, faqEntryInput(['slug' => 'parkplaetze', 'question' => 'Neue Frage', 'published' => true]));
    app()->forgetScopedInstances();
    $this->get('/help')->assertHeader('X-Page-Cache', 'miss')->assertSee('Neue Frage');
});

it('shows member entries to a signed-in search and never caches it', function (): void {
    config([
        'cache.stores.page-cache-test' => ['driver' => 'array', 'serialize' => true],
        'cache.brand_store' => 'page-cache-test',
        'platform.page_cache.enabled' => true,
        'security.csp.mode' => 'enforce',
    ]);
    app()->forgetScopedInstances();
    $this->withBrand($this->brand);
    faqPublicFixture();
    $cookie = Str::slug((string) config('app.name'), '_').'_'.$this->brand->slug.'_session';

    $this->withUnencryptedCookie($cookie, 'x')->actingAs(User::factory()->create())->get('/help?q=ZEBRAGEHEIM')
        ->assertOk()->assertHeaderMissing('X-Page-Cache')->assertSee('ZEBRAGEHEIM Frage');

    app()->forgetScopedInstances();
    auth()->forgetGuards();
    $this->unencryptedCookies = [];
    $this->get('/help?q=ZEBRAGEHEIM')->assertOk()->assertHeaderMissing('X-Page-Cache')->assertDontSee('ZEBRAGEHEIM Frage');
});

it('cuts the search term to 100 characters', function (): void {
    $category = faqCategory(['slug' => 'k', 'published_at' => now()]);
    faqEntry($category, ['question' => str_repeat('a', 100), 'slug' => 'lang', 'published_at' => now()]);

    $this->get('/help?q='.str_repeat('a', 100).'zzz')->assertOk()->assertSee(str_repeat('a', 100));
    $this->get('/help?q='.str_repeat('a', 100).'zzz')->assertInertia(fn ($page) => $page->has('categories.0.entries', 1));
});

it('keeps the help page in position order while a term is typed, not in match order', function (): void {
    $category = faqCategory(['title' => 'Tickets', 'slug' => 'tickets', 'position' => 0, 'published_at' => now()]);
    // By match quality alone these would come third, first and second.
    faqEntry($category, ['question' => 'Where do I find a ticket?', 'slug' => 'contains', 'answer' => 'x', 'position' => 0, 'published_at' => now()]);
    faqEntry($category, ['question' => 'Ticket', 'slug' => 'exact', 'answer' => 'x', 'position' => 1, 'published_at' => now()]);
    faqEntry($category, ['question' => 'Ticket prices', 'slug' => 'prefix', 'answer' => 'x', 'position' => 2, 'published_at' => now()]);
    faqEntry($category, ['question' => 'Parking', 'slug' => 'answer-only', 'answer' => 'No ticket needed.', 'position' => 3, 'published_at' => now()]);

    $this->get('/help?q=ticket')->assertOk()->assertInertia(fn ($page) => $page
        ->where('categories.0.entries', fn ($entries) => collect($entries)->pluck('slug')->all() === ['contains', 'exact', 'prefix', 'answer-only']));

    // Accent-insensitive since the console search; the order is still the page's.
    faqEntry($category, ['question' => 'Zürich ticket', 'slug' => 'zurich', 'answer' => 'x', 'position' => 4, 'published_at' => now()]);
    $this->get('/help?q=zurich')->assertOk()->assertInertia(fn ($page) => $page->where('categories.0.entries.0.slug', 'zurich'));
});
