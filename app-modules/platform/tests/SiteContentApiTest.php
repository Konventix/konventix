<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandMenuItem;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\StaticPage;

/**
 * Pages, menu and footer through the token API (#741): the console's Queries
 * and Actions, so the block validation, the link whitelist and the audit are
 * the console's. Helper names are prefixed `siteApi`.
 */

/**
 * @param  list<string>|null  $permissions
 * @return array{secret: string, brand: Brand, token: ApiToken}
 */
function siteApiWorld(?array $permissions = null): array
{
    [$operator, $token, $secret] = apiTokenFor($permissions ?? ['platform.view-static-pages', 'platform.manage-static-pages', 'platform.manage-brand-menu', 'platform.manage-footer-links']);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    return ['secret' => $secret, 'brand' => $brand, 'token' => $token];
}

/** @return list<string> */
function siteApiAudited(): array
{
    return DB::table('audit_log_entries')->where('action', 'like', 'platform.page-%')->orWhere('action', 'like', 'platform.menu-%')->orWhere('action', 'like', 'platform.footer-%')->orderBy('id')->pluck('action')->all();
}

it('creates, lists, shows and deletes a page by slug, and audits each write with the token', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'token' => $token] = siteApiWorld();
    $headers = apiHeaders($secret);
    $body = ['title' => 'About', 'slug' => 'about', 'published' => true, 'blocks' => [['type' => 'text', 'data' => ['heading' => null, 'body' => 'Hello']]]];

    $this->putJson(apiUrl('brands/sxlan/static-pages/about'), $body, $headers)->assertOk()->assertJsonPath('data.blocks.0.type', 'text');
    $this->putJson(apiUrl('brands/sxlan/static-pages/other'), [...$body, 'title' => 'Other', 'slug' => 'other'], $headers)->assertOk();

    $this->getJson(apiUrl('brands/sxlan/static-pages'), $headers)->assertOk()
        ->assertJsonPath('meta.count', 2)->assertJsonPath('data.0.slug', 'about')->assertJsonMissingPath('data.0.blocks');
    $this->getJson(apiUrl('brands/sxlan/static-pages?search=oth'), $headers)->assertOk()->assertJsonPath('meta.count', 1);
    $this->getJson(apiUrl('brands/sxlan/static-pages/about'), $headers)->assertOk()->assertJsonPath('data.title', 'About')->assertJsonPath('data.published', true);
    $this->deleteJson(apiUrl('brands/sxlan/static-pages/about'), [], $headers)->assertNoContent();
    $this->getJson(apiUrl('brands/sxlan/static-pages/about'), $headers)->assertNotFound();
    $this->deleteJson(apiUrl('brands/sxlan/static-pages/about'), [], $headers)->assertNotFound();

    expect(StaticPage::withoutBrandScope()->where('brand_id', $brand->getKey())->pluck('slug')->all())->toBe(['other'])
        ->and(siteApiAudited())->toBe(['platform.page-created', 'platform.page-saved', 'platform.page-created', 'platform.page-saved', 'platform.page-deleted']);

    $entry = DB::table('audit_log_entries')->where('action', 'platform.page-deleted')->sole();
    expect($entry->actor_type)->toBe('api_token')->and($entry->actor_id)->toBe((string) $token->getKey());
});

it('refuses blocks the console would refuse, and leaves nothing behind for a retry', function (): void {
    ['secret' => $secret, 'brand' => $brand] = siteApiWorld();

    foreach (range(1, 2) as $_) {
        $this->putJson(apiUrl('brands/sxlan/static-pages/bad'), ['title' => 'Bad', 'slug' => 'bad', 'published' => true, 'blocks' => [['type' => 'no-such-block', 'data' => []]]], apiHeaders($secret))
            ->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    }

    expect(StaticPage::withoutBrandScope()->where('brand_id', $brand->getKey())->count())->toBe(0)
        ->and(siteApiAudited())->toBe([]);
});

it('runs a dry run of each site write and leaves the database as it was', function (): void {
    ['secret' => $secret, 'brand' => $brand] = siteApiWorld();
    $headers = apiHeaders($secret);
    $this->putJson(apiUrl('brands/sxlan/static-pages/about'), ['title' => 'About', 'slug' => 'about', 'published' => true, 'blocks' => []], $headers)->assertOk();
    $before = siteApiAudited();

    $this->putJson(apiUrl('brands/sxlan/static-pages/new?dryRun=true'), ['title' => 'New', 'slug' => 'new', 'published' => true, 'blocks' => []], $headers)
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.title', 'New');
    $this->putJson(apiUrl('brands/sxlan/static-pages/about?dryRun=true'), ['title' => 'Changed', 'slug' => 'about', 'published' => false, 'blocks' => []], $headers)->assertOk()->assertJsonPath('data.title', 'Changed');
    $this->putJson(apiUrl('brands/sxlan/static-pages/bad?dryRun=true'), ['title' => 'Bad', 'slug' => 'bad', 'blocks' => [['type' => 'no-such-block', 'data' => []]]], $headers)->assertStatus(422);
    $this->putJson(apiUrl('brands/sxlan/menu?dryRun=true'), ['items' => [['key' => 'a', 'kind' => 'url', 'label' => 'Home', 'url' => '/']]], $headers)->assertOk()->assertJsonCount(1, 'data.items');
    $this->putJson(apiUrl('brands/sxlan/footer-links?dryRun=true'), ['links' => [['label' => 'Imprint', 'kind' => 'url', 'url' => '/imprint']]], $headers)->assertOk();
    $this->putJson(apiUrl('brands/sxlan/footer-columns?dryRun=true'), ['columns' => [['heading' => 'Info', 'blocks' => []]]], $headers)->assertOk();
    $this->deleteJson(apiUrl('brands/sxlan/static-pages/about?dryRun=true'), [], $headers)->assertNoContent()->assertHeader('Konventix-Dry-Run', 'true');

    expect(StaticPage::withoutBrandScope()->where('brand_id', $brand->getKey())->pluck('title', 'slug')->all())->toBe(['about' => 'About'])
        ->and(BrandMenuItem::withoutBrandScope()->forBrand($brand->getKey())->count())->toBe(0)
        ->and(FooterColumn::query()->count())->toBe(0)
        ->and(DB::table('footer_links')->count())->toBe(0)
        ->and(siteApiAudited())->toBe($before);
});

it('answers 404 for another operator\'s brand and writes nothing', function (): void {
    ['secret' => $secret] = siteApiWorld();
    Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'foreign']);
    $headers = apiHeaders($secret);

    $this->getJson(apiUrl('brands/foreign/static-pages'), $headers)->assertNotFound();
    $this->putJson(apiUrl('brands/foreign/static-pages/x'), ['title' => 'X', 'slug' => 'x', 'blocks' => []], $headers)->assertNotFound();
    $this->putJson(apiUrl('brands/foreign/menu'), ['items' => []], $headers)->assertNotFound();
    $this->putJson(apiUrl('brands/foreign/footer-columns'), ['columns' => []], $headers)->assertNotFound();

    expect(StaticPage::withoutBrandScope()->count())->toBe(0)->and(siteApiAudited())->toBe([]);
});

it('replaces a brand\'s menu as a whole, refuses a script destination, and audits', function (): void {
    ['secret' => $secret, 'brand' => $brand] = siteApiWorld();
    $headers = apiHeaders($secret);
    $items = [
        ['key' => 'a', 'kind' => 'url', 'label' => 'Home', 'url' => '/'],
        ['key' => 'b', 'kind' => 'parent', 'label' => 'More'],
        ['key' => 'c', 'kind' => 'url', 'label' => 'Docs', 'url' => 'https://docs.example.test', 'parentKey' => 'b', 'opensInNewTab' => true],
    ];

    $this->putJson(apiUrl('brands/sxlan/menu'), ['items' => $items], $headers)->assertOk()->assertJsonCount(3, 'data.items');
    $this->getJson(apiUrl('brands/sxlan/menu'), $headers)->assertOk()->assertJsonPath('data.items.0.label', 'Home');

    $this->putJson(apiUrl('brands/sxlan/menu'), ['items' => [['key' => 'x', 'kind' => 'url', 'label' => 'Bad', 'url' => 'javascript:alert(1)']]], $headers)
        ->assertStatus(422)->assertJsonValidationErrors('items.0.url');
    $this->putJson(apiUrl('brands/sxlan/menu'), ['items' => [['key' => 'x', 'kind' => 'url', 'label' => 'Orphan', 'url' => '/', 'parentKey' => 'nope']]], $headers)->assertStatus(422);

    expect(BrandMenuItem::withoutBrandScope()->forBrand($brand->getKey())->count())->toBe(3)
        ->and(siteApiAudited())->toBe(['platform.menu-saved']);
});

it('shows a brand\'s footer and replaces its links and columns, audited', function (): void {
    ['secret' => $secret, 'brand' => $brand] = siteApiWorld();
    $headers = apiHeaders($secret);

    $this->putJson(apiUrl('brands/sxlan/footer-links'), ['links' => [['label' => 'Imprint', 'kind' => 'url', 'url' => '/imprint']]], $headers)->assertOk();
    $this->putJson(apiUrl('brands/sxlan/footer-columns'), ['columns' => [['heading' => 'Info', 'blocks' => [['type' => 'text', 'data' => ['heading' => null, 'body' => 'Hi']]]]]], $headers)
        ->assertOk()->assertJsonPath('data.columns.0.heading', 'Info')->assertJsonPath('data.links.0.label', 'Imprint');
    $this->getJson(apiUrl('brands/sxlan/footer'), $headers)->assertOk()->assertJsonCount(1, 'data.columns')->assertJsonCount(1, 'data.links');

    // Only footer block types; a hero is not one.
    $this->putJson(apiUrl('brands/sxlan/footer-columns'), ['columns' => [['heading' => null, 'blocks' => [['type' => 'hero', 'data' => []]]]]], $headers)->assertStatus(422);
    // The brand is the route's: a brandId in the body changes nothing.
    $this->putJson(apiUrl('brands/sxlan/footer-columns'), ['brandId' => null, 'columns' => []], $headers)->assertOk();

    expect(FooterColumn::query()->where('brand_id', $brand->getKey())->count())->toBe(0)
        ->and(FooterColumn::query()->whereNull('brand_id')->count())->toBe(0)
        ->and(siteApiAudited())->toBe(['platform.footer-links-saved', 'platform.footer-columns-saved', 'platform.footer-columns-saved']);
});

it('refuses each write to a token without that capability, dry run or not', function (): void {
    ['secret' => $secret, 'brand' => $brand] = siteApiWorld(['platform.view-static-pages']);
    $headers = apiHeaders($secret);
    $page = new StaticPage(['title' => 'X', 'slug' => 'x', 'blocks' => []]);
    $page->brand_id = $brand->getKey();
    $page->save();

    $this->getJson(apiUrl('brands/sxlan/static-pages'), $headers)->assertOk();
    $this->putJson(apiUrl('brands/sxlan/static-pages/x'), ['title' => 'X', 'slug' => 'x', 'published' => false, 'blocks' => []], $headers)->assertForbidden();
    $this->deleteJson(apiUrl('brands/sxlan/static-pages/x'), [], $headers)->assertForbidden();
    $this->getJson(apiUrl('brands/sxlan/menu'), $headers)->assertForbidden();
    $this->putJson(apiUrl('brands/sxlan/menu'), ['items' => []], $headers)->assertForbidden();
    $this->getJson(apiUrl('brands/sxlan/footer'), $headers)->assertForbidden();
    $this->putJson(apiUrl('brands/sxlan/footer-columns'), ['columns' => []], $headers)->assertForbidden();
    $this->putJson(apiUrl('brands/sxlan/menu?dryRun=true'), ['items' => []], $headers)->assertForbidden();

    expect(siteApiAudited())->toBe([]);
});

it('saves the switch from the token API and keeps it when a client does not send it', function (): void {
    ['secret' => $secret] = siteApiWorld();
    $headers = apiHeaders($secret);
    $body = ['title' => 'Fun', 'slug' => 'fun', 'published' => true, 'blocks' => []];

    $this->putJson(apiUrl('brands/sxlan/static-pages/fun'), $body, $headers)->assertOk()->assertJsonPath('data.commentsEnabled', false);
    $this->putJson(apiUrl('brands/sxlan/static-pages/fun'), [...$body, 'commentsEnabled' => true], $headers)->assertOk()->assertJsonPath('data.commentsEnabled', true);
    // A client that never heard of the switch must not reset it.
    $this->putJson(apiUrl('brands/sxlan/static-pages/fun'), [...$body, 'title' => 'Fun 2'], $headers)->assertOk()->assertJsonPath('data.commentsEnabled', true);
    $this->getJson(apiUrl('brands/sxlan/static-pages/fun'), $headers)->assertOk()->assertJsonPath('data.commentsEnabled', true);
    $this->putJson(apiUrl('brands/sxlan/static-pages/fun'), [...$body, 'commentsEnabled' => false], $headers)->assertOk()->assertJsonPath('data.commentsEnabled', false);
});
