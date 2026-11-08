<?php

declare(strict_types=1);

use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\EventLanDetails;
use Konventix\Event\Models\LppsBrandSettings;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * The console half of LAN Party Publishing (D-PUB-01, D-PUB-02, #757): the
 * brand's switch and links (a card on the brand edit page, behind
 * `platform.manage-brands`) and an event's LAN details with its "not listed"
 * switch (a card on the event edit page, behind `event.update-event`). Every
 * save is audited; every refusal is tested next to its success.
 */
const LPPS_ADMIN = 'http://admin.eventsadmin.test';

/** @return array<string, mixed> */
function lppsLanPayload(array $overrides = []): array
{
    return [
        'notListed' => false,
        'attendanceMode' => 1,
        'sleeping' => 12,
        'hasShowers' => true,
        'alcoholPolicy' => 10,
        'smokingPolicy' => 2,
        'agePolicy' => 5,
        'foodPolicy' => 10,
        'networkMbps' => 1000,
        'internetMbps' => null,
        'wifiMbps' => 300,
        ...$overrides,
    ];
}

it('saves the brand\'s switch and links and audits it', function (): void {
    [$operator, $admin] = eventsAdminOperator(['platform.access-admin', 'platform.manage-brands']);
    $brand = test()->withBrand(Brand::factory()->for($operator)->create());

    $this->actingAs($admin)
        ->put(LPPS_ADMIN.'/admin/brands/'.$brand->getKey().'/lpps-settings', [
            'enabled' => true,
            'steamGroupUrl' => 'https://steamcommunity.com/groups/sxlan',
            'discordInviteUrl' => 'https://discord.gg/sxlan',
        ])
        ->assertRedirect();

    $row = LppsBrandSettings::forBrand((string) $brand->getKey());
    $entry = AuditLogEntry::query()->where('action', 'lpps.settings-saved')->sole();

    expect($row->enabled)->toBeTrue()
        ->and($row->steam_group_url)->toBe('https://steamcommunity.com/groups/sxlan')
        ->and($row->discord_invite_url)->toBe('https://discord.gg/sxlan')
        ->and($entry->subject_id)->toBe($brand->getKey())
        ->and($entry->brand_id)->toBe($brand->getKey())
        ->and($entry->actor_user_id)->toBe($admin->getKey())
        // The audit entry says whether a link is set, never the link.
        ->and(json_encode($entry->context))->not->toContain('steamcommunity');
});

it('refuses a link that is not https on the service it names', function (string $field, string $url): void {
    [$operator, $admin] = eventsAdminOperator(['platform.access-admin', 'platform.manage-brands']);
    $brand = test()->withBrand(Brand::factory()->for($operator)->create());

    $this->actingAs($admin)
        ->put(LPPS_ADMIN.'/admin/brands/'.$brand->getKey().'/lpps-settings', ['enabled' => true, $field => $url])
        ->assertSessionHasErrors($field);

    expect(LppsBrandSettings::withoutBrandScope()->count())->toBe(0);
})->with([
    'steam, plain http' => ['steamGroupUrl', 'http://steamcommunity.com/groups/x'],
    'steam, another host' => ['steamGroupUrl', 'https://steamcommunity.com.evil.test/groups/x'],
    'discord, another host' => ['discordInviteUrl', 'https://example.test/invite/x'],
    'discord, plain http' => ['discordInviteUrl', 'http://discord.gg/x'],
]);

it('refuses the brand settings without the right to manage the brand, and for a brand outside the scope', function (): void {
    [$operator, $manager] = eventsAdminOperator(['platform.access-admin', 'platform.manage-brands']);
    $brand = test()->withBrand(Brand::factory()->for($operator)->create());

    $this->actingAs(eventsAdminOther(['platform.access-admin', 'platform.view-brands']))
        ->put(LPPS_ADMIN.'/admin/brands/'.$brand->getKey().'/lpps-settings', ['enabled' => true])
        ->assertForbidden();

    $foreign = Brand::factory()->for(Operator::factory()->create())->create();

    $this->actingAs($manager)
        ->put(LPPS_ADMIN.'/admin/brands/'.$foreign->getKey().'/lpps-settings', ['enabled' => true])
        ->assertNotFound();

    expect(LppsBrandSettings::withoutBrandScope()->count())->toBe(0);
});

it('shows the LAN directory card on the brand edit page to someone who may save it only', function (): void {
    [$operator, $admin] = eventsAdminOperator(['platform.access-admin', 'platform.view-brands', 'platform.manage-brands']);
    $brand = test()->withBrand(Brand::factory()->for($operator)->create());
    LppsBrandSettings::forBrand((string) $brand->getKey())->forceFill(['brand_id' => $brand->getKey(), 'enabled' => true])->save();

    $this->actingAs($admin)
        ->get(LPPS_ADMIN.'/admin/brands/'.$brand->getKey().'/edit')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('settingsCards', fn ($cards): bool => collect($cards)->contains(
                fn (array $card): bool => $card['component'] === 'event/admin/LppsBrandSettingsCard'
                    && $card['props']['settings']['enabled'] === true,
            )));

    $this->actingAs(eventsAdminOther(['platform.access-admin', 'platform.view-brands']))
        ->get(LPPS_ADMIN.'/admin/brands/'.$brand->getKey().'/edit')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('settingsCards', fn ($cards): bool => ! collect($cards)->contains(
                fn (array $card): bool => $card['component'] === 'event/admin/LppsBrandSettingsCard',
            )));
});

it('saves an event\'s LAN details, creating the one record and then updating it, and audits it', function (): void {
    [$admin, $event] = eventsAdminEditable();

    $this->actingAs($admin)
        ->put(LPPS_ADMIN.'/admin/events/'.$event->getKey().'/lan-details', lppsLanPayload(['notListed' => true]))
        ->assertRedirect();
    $this->actingAs($admin)
        ->put(LPPS_ADMIN.'/admin/events/'.$event->getKey().'/lan-details', lppsLanPayload(['sleeping' => 4, 'wifiMbps' => null]))
        ->assertRedirect();

    $row = EventLanDetails::withoutBrandScope()->where('event_id', $event->getKey())->sole();

    expect($row->not_listed)->toBeFalse()
        ->and($row->sleeping)->toBe(4)
        ->and($row->alcohol_policy)->toBe(10)
        ->and($row->has_showers)->toBeTrue()
        ->and($row->network_mbps)->toBe(1000)
        ->and($row->internet_mbps)->toBeNull()
        ->and($row->wifi_mbps)->toBeNull();

    $entries = AuditLogEntry::query()->where('action', 'event.lan-details-saved')->get();

    expect($entries)->toHaveCount(2)
        ->and($entries->first()->subject_id)->toBe($event->getKey())
        ->and($entries->first()->actor_user_id)->toBe($admin->getKey());
});

it('refuses a policy bit the standard does not define for that field', function (string $field, int $value): void {
    [$admin, $event] = eventsAdminEditable();

    $this->actingAs($admin)
        ->put(LPPS_ADMIN.'/admin/events/'.$event->getKey().'/lan-details', lppsLanPayload([$field => $value]))
        ->assertSessionHasErrors($field);

    expect(EventLanDetails::withoutBrandScope()->count())->toBe(0);
})->with([
    'attendance 8 is reserved' => ['attendanceMode', 8],
    'attendance 3 plus the reserved bit' => ['attendanceMode', 11],
    'out of range' => ['sleeping', 16],
    'negative' => ['foodPolicy', -1],
]);

it('refuses LAN details without the right to edit the event, and for an event outside the scope', function (): void {
    [$admin, $event] = eventsAdminEditable();
    $this->actingAs(eventsAdminOther(['platform.access-admin', 'event.view-events']))
        ->put(LPPS_ADMIN.'/admin/events/'.$event->getKey().'/lan-details', lppsLanPayload())
        ->assertForbidden();

    $foreign = Event::withoutBrandScope()->forceCreate([
        ...Event::factory()->make()->getAttributes(),
        'brand_id' => Brand::factory()->for(Operator::factory()->create())->create()->getKey(),
    ]);

    $this->actingAs($admin)
        ->put(LPPS_ADMIN.'/admin/events/'.$foreign->getKey().'/lan-details', lppsLanPayload())
        ->assertNotFound();

    expect(EventLanDetails::withoutBrandScope()->count())->toBe(0);
});

it('offers the LAN details card on the event edit page only while the brand has LPPS on', function (): void {
    [$admin, $event] = eventsAdminEditable();

    $this->actingAs($admin)
        ->get(LPPS_ADMIN.'/admin/events/'.$event->getKey().'/edit')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('admin/events/Edit')->where('lan', null));

    LppsBrandSettings::forBrand((string) $event->brand_id)->forceFill(['brand_id' => $event->brand_id, 'enabled' => true])->save();
    app(BrandCache::class)->bump((string) $event->brand_id);
    EventLanDetails::withoutBrandScope()->forceCreate(['brand_id' => $event->brand_id, 'event_id' => $event->getKey(), 'sleeping' => 8, 'not_listed' => true]);

    $this->actingAs($admin)
        ->get(LPPS_ADMIN.'/admin/events/'.$event->getKey().'/edit')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('lan.eventId', $event->getKey())
            ->where('lan.details.sleeping', 8)
            ->where('lan.details.notListed', true)
            ->where('lan.fields.0.property', 'attendanceMode')
            ->where('lan.fields.1.options.3', ['value' => 8, 'label' => 'Camping']));
});

it('moves the published document when LAN details are saved, without waiting for the cache window', function (): void {
    [$admin, $event] = eventsAdminEditable();
    $brand = Brand::query()->findOrFail($event->brand_id);
    $event->forceFill(['state' => 'published', 'ends_at' => '2099-01-02 12:00:00'])->save();
    $event->venues()->attach(Venue::factory()->create()->getKey(), ['is_primary' => true, 'brand_id' => $brand->getKey()]);
    LppsBrandSettings::forBrand((string) $brand->getKey())->forceFill(['brand_id' => $brand->getKey(), 'enabled' => true])->save();
    $brand->domains()->create(['host' => 'lpps-console.test', 'is_primary' => true]);
    $document = 'http://lpps-console.test/.well-known/lan-party.json';

    $first = $this->get($document);
    expect($first->json('organisation.venues.0.events.0'))->not->toHaveKey('sleeping');

    $this->actingAs($admin)
        ->put(LPPS_ADMIN.'/admin/events/'.$event->getKey().'/lan-details', lppsLanPayload(['sleeping' => 8]))
        ->assertRedirect();

    $this->get($document)->assertJsonPath('organisation.venues.0.events.0.sleeping', 8);

    // Marking it "not listed" takes it out of the document.
    $this->actingAs($admin)
        ->put(LPPS_ADMIN.'/admin/events/'.$event->getKey().'/lan-details', lppsLanPayload(['notListed' => true]))
        ->assertRedirect();

    $this->get($document)->assertJsonPath('organisation.venues', []);
});
