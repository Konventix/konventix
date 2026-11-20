<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Documents\TicketQr;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EventSummary;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Models\Operator;

/**
 * The Devices tab (entrance PWA design §4.2, D-ENT-01): list, add, pairing QR
 * shown once, revoke. Every test runs at 2026-10-16 18:00 UTC, and
 * `attendeeFixture()` gives the event a summary that ends 2026-10-18 18:00
 * Europe/Berlin (= 16:00 UTC). Every brand-owned row is created before the
 * first admin-host request (.ai/rules/tests.md). A changed page needs
 * `npm run build && npm run build:ssr` first.
 */
beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-10-16 18:00:00', 'UTC'));
});

it('lists the event\'s door devices with their status and leaves out other events and the console checkpoint', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create(['name' => 'North gate']);
    $console = Checkpoint::factory()->forEvent($eventId)->create(['kind' => CheckpointKind::Console]);
    $elsewhere = Checkpoint::factory()->forEvent((string) Str::ulid())->create();

    EntranceDevice::factory()->create(['checkpoint_id' => $door->id, 'label' => 'Active one', 'expires_at' => now()->addDay()]);
    EntranceDevice::factory()->create(['checkpoint_id' => $door->id, 'label' => 'Legacy one']);
    EntranceDevice::factory()->revoked()->create(['checkpoint_id' => $door->id, 'label' => 'Revoked one', 'expires_at' => now()->addDay()]);
    EntranceDevice::factory()->expired()->create(['checkpoint_id' => $door->id, 'label' => 'Expired one']);
    EntranceDevice::factory()->create(['checkpoint_id' => $console->id, 'label' => 'On console']);
    EntranceDevice::factory()->create(['checkpoint_id' => $elsewhere->id, 'label' => 'Other event']);
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $eventId, 'devices'))
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $rows = collect($page->toArray()['props']['devices'])->keyBy('label');

            // Derivation: four devices sit on the event's door; the console
            // checkpoint's and the other event's are not listed. Revoked wins
            // over a future expiry; an expiry in the past reads expired; no
            // expiry (legacy) reads active.
            expect($rows->keys()->sort()->values()->all())->toBe(['Active one', 'Expired one', 'Legacy one', 'Revoked one'])
                ->and($rows['Active one']['status'])->toBe('active')
                ->and($rows['Legacy one']['status'])->toBe('active')
                ->and($rows['Revoked one']['status'])->toBe('revoked')
                ->and($rows['Expired one']['status'])->toBe('expired')
                ->and($rows['Active one']['checkpointName'])->toBe('North gate');
        })
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/entrance/Devices')
            ->where('tabs.current', 'devices')
            // Later slices add tabs for the same permission; this slice only pins its own two.
            ->where('tabs.tabs', fn ($tabs) => collect($tabs)->intersect(['devices', 'checkpoints'])->count() === 2)
            ->has('checkpoints', 1)
            ->where('checkpoints.0.name', 'North gate')
            ->where('issued', null));
});

it('proposes event end plus twelve hours as the default expiry, and now plus twelve when the event is over', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $running] = attendeeFixture($brand);
    ['eventId' => $over] = attendeeFixture($brand);
    EventSummary::withoutBrandScope()->where('event_id', $over)->update(['ends_at' => '2026-10-10 12:00:00']);
    [$operator, $admin] = entranceConsole($brand);

    $expected = function (string $eventId) use ($operator, $admin): CarbonImmutable {
        $found = null;

        $this->actingAs($admin)
            ->get(entranceConsoleUrl($operator, $eventId, 'devices'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$found): void {
                $found = CarbonImmutable::parse((string) $page->toArray()['props']['defaultExpiresAt']);
            });

        return $found;
    };

    // Derivation: the running event ends 2026-10-18 18:00 Berlin (CEST, +02:00)
    // = 16:00 UTC, plus 12 h = 2026-10-19 04:00 UTC. The finished event's end
    // plus 12 h is before now (18:00 UTC on the 16th), so it is now + 12 h =
    // 2026-10-17 06:00 UTC.
    expect($expected($running)->equalTo(CarbonImmutable::parse('2026-10-19 04:00:00', 'UTC')))->toBeTrue()
        ->and($expected($over)->equalTo(CarbonImmutable::parse('2026-10-17 06:00:00', 'UTC')))->toBeTrue();
});

it('creates a device, redirects, and shows the pairing QR and token once', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create(['name' => 'North gate']);
    [$operator, $admin] = entranceConsole($brand);
    $expiry = '2026-10-17T06:00:00+00:00';

    $this->actingAs($admin)
        ->post(entranceConsoleUrl($operator, $eventId, 'devices'), ['label' => 'Tablet 1', 'checkpointId' => $door->id, 'expiresAt' => $expiry])
        ->assertSessionHasNoErrors()
        ->assertRedirect(entranceConsoleUrl($operator, $eventId, 'devices'));

    $device = EntranceDevice::withoutBrandScope()->sole();
    $base = app(BrandUrl::class)->baseFor($brand);
    $token = null;

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $eventId, 'devices'))
        ->assertOk()
        ->assertInertia(function (Assert $page) use ($device, $base, &$token): void {
            $issued = $page->toArray()['props']['issued'];
            $token = $issued['token'];

            // Derivation: the QR encodes <brand origin>/entrance#pair=<token>;
            // the SVG is bacon's inline markup; the label is the device's.
            expect($issued['deviceId'])->toBe($device->id)
                ->and($issued['label'])->toBe('Tablet 1')
                ->and($issued['pairUrl'])->toBe($base.'/entrance#pair='.$issued['token'])
                ->and($issued['qrSvg'])->toStartWith('<svg')
                ->and(EntranceDevice::hashToken($issued['token']))->toBe($device->token_hash);
        });

    // Shown once: the next visit has no token, and the stored row never had it.
    $this->app->forgetScopedInstances();
    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $eventId, 'devices'))
        ->assertInertia(fn (Assert $page) => $page->where('issued', null));

    expect($device->fresh()->token_hash)->not->toBe($token);

    $audit = AuditLogEntry::query()->where('action', 'admission.entrance-device.created')->sole();
    expect($audit->actor_user_id)->toBe($admin->id);
});

it('paints its own white quiet zone into the pairing QR', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $door = Checkpoint::factory()->forEvent($eventId)->create();
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)
        ->post(entranceConsoleUrl($operator, $eventId, 'devices'), ['label' => 'T', 'checkpointId' => $door->id, 'expiresAt' => '2026-10-17T06:00:00+00:00']);

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $eventId, 'devices'))
        ->assertInertia(function (Assert $page): void {
            $issued = $page->toArray()['props']['issued'];

            // Derivation: a margin of 4 modules changes the module offset
            // against a margin of 0 for the same payload, and the SVG
            // carries its own light background rect.
            expect($issued['qrSvg'])->toBe(app(TicketQr::class)->svg($issued['pairUrl'], TicketQr::QUIET_ZONE_MODULES))
                ->not->toBe(app(TicketQr::class)->svg($issued['pairUrl'], 0))
                ->and($issued['qrSvg'])->toMatch('/<rect[^>]*fill="#ffffff"/i');
        });
});

it('shows the token only on the very next request, and only for its own event', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    ['eventId' => $otherId] = attendeeFixture($brand);
    [$operator, $admin] = entranceConsole($brand);
    $post = fn (string $id) => $this->actingAs($admin)
        ->post(entranceConsoleUrl($operator, $id, 'devices'), ['label' => 'T', 'expiresAt' => '2026-10-17T06:00:00+00:00'])
        ->assertSessionHasNoErrors();

    // (a) the redirect was not followed: another page consumes the flash.
    $post($eventId);
    $this->actingAs($admin)->get(entranceConsoleUrl($operator, $eventId))->assertRedirect();
    $this->actingAs($admin)->get(entranceConsoleUrl($operator, $eventId, 'devices'))
        ->assertInertia(fn (Assert $page) => $page->where('issued', null));

    // (b) issued for event A, the very next request is event B's tab: not shown.
    $post($eventId);
    $this->actingAs($admin)->get(entranceConsoleUrl($operator, $otherId, 'devices'))
        ->assertInertia(fn (Assert $page) => $page->where('issued', null));
});

it('has no pairing link for a brand without a domain, but still shows the token', function (): void {
    $brand = $this->withBrand(ticketOperatorBrand());
    ['eventId' => $eventId] = attendeeFixture($brand);
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)
        ->post(entranceConsoleUrl($operator, $eventId, 'devices'), ['label' => 'Tablet', 'expiresAt' => '2026-10-17T06:00:00+00:00'])
        ->assertSessionHasNoErrors();

    $this->actingAs($admin)
        ->get(entranceConsoleUrl($operator, $eventId, 'devices'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('issued.pairUrl', null)
            ->where('issued.qrSvg', null)
            ->where('issued.label', 'Tablet'));

    // The event had no door, so "Haupteingang" was created with the device.
    expect(Checkpoint::withoutBrandScope()->doors()->where('event_id', $eventId)->sole()->name)->toBe('Haupteingang');
});

it('validates the form: label, expiry in the future, a door of this event', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $elsewhere = Checkpoint::factory()->forEvent((string) Str::ulid())->create();
    [$operator, $admin] = entranceConsole($brand);
    $url = entranceConsoleUrl($operator, $eventId, 'devices');

    $this->actingAs($admin)->post($url, ['label' => '', 'expiresAt' => '2026-10-17T06:00:00+00:00'])->assertSessionHasErrors('label');
    $this->actingAs($admin)->post($url, ['label' => str_repeat('x', 61), 'expiresAt' => '2026-10-17T06:00:00+00:00'])->assertSessionHasErrors('label');
    $this->actingAs($admin)->post($url, ['label' => 'T', 'expiresAt' => null])->assertSessionHasErrors('expiresAt');
    $this->actingAs($admin)->post($url, ['label' => 'T', 'expiresAt' => '2026-10-16T18:00:00+00:00'])->assertSessionHasErrors('expiresAt');
    $this->actingAs($admin)->post($url, ['label' => 'T', 'expiresAt' => '2026-10-17T06:00:00+00:00', 'checkpointId' => $elsewhere->id])->assertSessionHasErrors('checkpointId');

    expect(EntranceDevice::withoutBrandScope()->count())->toBe(0);
});

it('revokes a device of the event, once, with an audit entry', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    $lane = entranceTestLane($eventId);
    [$operator, $admin] = entranceConsole($brand);

    $this->actingAs($admin)
        ->post(entranceConsoleUrl($operator, $eventId, "devices/{$lane['device']->id}/revoke"))
        ->assertSessionHasNoErrors();

    // A second revoke changes nothing and audits nothing more.
    $this->actingAs($admin)
        ->post(entranceConsoleUrl($operator, $eventId, "devices/{$lane['device']->id}/revoke"))
        ->assertSessionHasNoErrors();

    $this->getJson('/api/entrance/signing-keys', entranceTestHeaders($lane['token']))->assertStatus(401);

    expect($lane['device']->fresh()->revoked_at)->not->toBeNull()
        ->and(AuditLogEntry::query()->where('action', 'admission.entrance-device.revoked')->sole()->actor_user_id)->toBe($admin->id);
});

it('is 403 without manage-checkpoints and 404 for another event\'s device or another operator', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    ['eventId' => $otherEventId] = attendeeFixture($brand);
    $foreignLane = entranceTestLane($otherEventId);
    [$operator, $admin] = entranceConsole($brand);
    // Same operator, same host: a second account without the capability.
    [, $nobody] = entranceConsole($brand, ['platform.access-admin']);
    $stranger = Operator::factory()->create();
    [$strangerOperator, $strangerAdmin] = entranceConsole($brand, operator: $stranger, host: 'admin.elsewhere.test');

    $this->actingAs($nobody)->get(entranceConsoleUrl($operator, $eventId, 'devices'))->assertForbidden();
    $this->actingAs($nobody)->post(entranceConsoleUrl($operator, $eventId, 'devices'), ['label' => 'T', 'expiresAt' => '2026-10-17T06:00:00+00:00'])->assertForbidden();

    // Derivation: the device belongs to a different event of the same brand.
    $this->actingAs($admin)->post(entranceConsoleUrl($operator, $eventId, "devices/{$foreignLane['device']->id}/revoke"))->assertNotFound();
    $this->actingAs($strangerAdmin)->get(entranceConsoleUrl($strangerOperator, $eventId, 'devices'))->assertNotFound();

    expect($foreignLane['device']->fresh()->revoked_at)->toBeNull();
});

it('answers 403 to a user without manage-checkpoints even for another event\'s device or an unknown one, 404 only to those who may', function (): void {
    $brand = $this->withBrand();
    ['eventId' => $eventId] = attendeeFixture($brand);
    ['eventId' => $otherEventId] = attendeeFixture($brand);
    $foreignLane = entranceTestLane($otherEventId);
    [$operator, $admin] = entranceConsole($brand);
    [, $nobody] = entranceConsole($brand, ['platform.access-admin']);

    $this->actingAs($nobody)->post(entranceConsoleUrl($operator, $eventId, "devices/{$foreignLane['device']->id}/revoke"))->assertForbidden();
    $this->actingAs($nobody)->post(entranceConsoleUrl($operator, $eventId, 'devices/'.Str::ulid().'/revoke'))->assertForbidden();
    $this->actingAs($admin)->post(entranceConsoleUrl($operator, $eventId, 'devices/'.Str::ulid().'/revoke'))->assertNotFound();

    expect($foreignLane['device']->fresh()->revoked_at)->toBeNull();
});
