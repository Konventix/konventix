<?php

declare(strict_types=1);

use Konventix\Event\Models\Event;
use Konventix\Event\Models\LppsBrandSettings;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Brand;

/**
 * `GET /.well-known/lan-party.json` on a brand host (D-PUB-01, D-PUB-02,
 * ADR-0100, #757): off until the brand switches LPPS on, then public,
 * stateless, cross-origin and cached for about five minutes. The document's
 * content is LanPartyDocumentTest.
 */
function lppsSwitchBrand(Brand $brand, bool $on): void
{
    LppsBrandSettings::forBrand((string) $brand->getKey())
        ->forceFill(['brand_id' => $brand->getKey(), 'enabled' => $on])
        ->save();
    app(BrandCache::class)->bump((string) $brand->getKey());
}

it('answers 404 while the brand has not switched LPPS on', function (): void {
    $this->withBrand();

    $this->get('/.well-known/lan-party.json')->assertNotFound();
});

it('answers 404 once the brand switches it off again', function (): void {
    $brand = $this->withBrand();
    lppsSwitchBrand($brand, true);
    $this->get('/.well-known/lan-party.json')->assertOk();

    lppsSwitchBrand($brand, false);

    $this->get('/.well-known/lan-party.json')->assertNotFound();
});

it('serves a schema-valid, public, cross-origin document without starting a session', function (): void {
    $brand = $this->withBrand();
    lppsSwitchBrand($brand, true);
    Event::factory()->published()->forVenue()->create(['name' => 'SX31', 'ends_at' => '2099-05-02 10:00:00']);

    $response = $this->get('/.well-known/lan-party.json');

    $response->assertOk()
        ->assertHeader('Content-Type', 'application/json')
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertHeaderMissing('Set-Cookie');

    expect($response->headers->get('Cache-Control'))->toContain('public')->toContain('max-age=300')
        ->and($response->headers->get('ETag'))->not->toBeNull()
        ->and(lppsSchemaErrors((string) $response->getContent()))->toBe([])
        ->and($response->json('organisation.venues.0.events.0.name'))->toBe('SX31')
        ->and($response->json('organisation.publisherUniqueId'))->toBe($brand->getKey());
});

it('answers a returning crawler with 304 when nothing changed', function (): void {
    $brand = $this->withBrand();
    lppsSwitchBrand($brand, true);

    $etag = $this->get('/.well-known/lan-party.json')->headers->get('ETag');

    $this->get('/.well-known/lan-party.json', ['If-None-Match' => $etag])->assertStatus(304);
});

it('holds the document for the cache window instead of rebuilding it per request', function (): void {
    $brand = $this->withBrand();
    lppsSwitchBrand($brand, true);
    Event::factory()->published()->forVenue()->create(['name' => 'Before', 'ends_at' => '2099-05-02 10:00:00']);
    $this->get('/.well-known/lan-party.json')->assertOk();

    Event::factory()->published()->forVenue()->create(['name' => 'After', 'ends_at' => '2099-05-02 10:00:00']);

    $names = collect($this->get('/.well-known/lan-party.json')->json('organisation.venues'))
        ->flatMap(fn (array $venue): array => $venue['events'])->pluck('name')->all();

    expect($names)->toBe(['Before']);
});

it('is the document of the brand whose host asked, never another brand\'s', function (): void {
    $mine = $this->withBrand();
    lppsSwitchBrand($mine, true);
    Event::factory()->published()->forVenue()->create(['name' => 'Mine', 'ends_at' => '2099-05-02 10:00:00']);

    $other = Brand::factory()->withDomain('other-lpps.test')->create();
    $this->withBrand($other);
    Event::factory()->published()->forVenue()->create(['name' => 'Theirs', 'ends_at' => '2099-05-02 10:00:00']);
    lppsSwitchBrand($other, true);

    $this->get('http://other-lpps.test/.well-known/lan-party.json')
        ->assertOk()
        ->assertJsonPath('organisation.publisherUniqueId', $other->getKey())
        ->assertJsonPath('organisation.venues.0.events.0.name', 'Theirs');
});

it('does not exist on the operator\'s host', function (): void {
    eventsAdminOperator();

    $this->get('http://admin.eventsadmin.test/.well-known/lan-party.json')->assertNotFound();
});

it('puts the discovery link in the head of the brand\'s pages only while LPPS is on', function (): void {
    $brand = $this->withBrand();
    $link = '<link rel="alternate" type="application/json" href="/.well-known/lan-party.json" title="LAN Party">';

    $this->get('/events')->assertOk()->assertDontSee($link, false);

    lppsSwitchBrand($brand, true);
    $this->get('/events')->assertOk()->assertSee($link, false);

    lppsSwitchBrand($brand, false);
    $this->get('/events')->assertOk()->assertDontSee($link, false);
});
