<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * ADR-0029: the registration-type and quota console — the offer (ADR-0005),
 * its price declaration (ADR-0017) and the quotas it draws on.
 *
 * Helper name prefixed with the module: Pest helpers are process-global
 * across every module's test files (.ai/rules/tests.md).
 */
it('403s the type console without the manage-registration-types capability', function (): void {
    [, $admin] = registrationTypeOperator(['platform.access-admin']);

    $this->actingAs($admin)
        ->get('http://admin.regtypes.test/admin/registration-types')
        ->assertForbidden();
});

it('projects events so the picker offers names, not ULIDs', function (): void {
    // ADR-0004: Registration may not read Event's models.
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);

    expect(EventSummary::withoutBrandScope()->where('event_id', $eventId)->value('name'))
        ->toBe('SXLan 2027');

    event(new EventDetailsUpdated(
        eventId: $eventId,
        brandId: $brand->id,
        slug: 'sxlan-2027',
        name: 'SXLan 2027 — Spring',
    ));

    expect(EventSummary::withoutBrandScope()->count())->toBe(1)
        ->and(EventSummary::withoutBrandScope()->where('event_id', $eventId)->value('name'))
        ->toBe('SXLan 2027 — Spring');
});

it('stops offering an archived event but keeps its name', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    event(new EventArchived(
        eventId: $eventId,
        brandId: $brand->id,
        archivedAt: now()->toIso8601String(),
    ));

    $this->actingAs($admin)
        ->get('http://admin.regtypes.test/admin/registration-types')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('events', 0));

    expect(EventSummary::withoutBrandScope()->where('event_id', $eventId)->value('name'))
        ->toBe('SXLan 2027');
});

it('creates an exhibitor type with grants, price and quota links', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $quota = Quota::factory()->create(['name' => 'Booths', 'capacity' => 40]);

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registration-types', [
            'brand_id' => $brand->id,
            'eventId' => $eventId,
            'name' => 'Exhibitor',
            'visibility' => 'public',
            'approval' => 'required',
            'settlement' => 'invoice',
            'confirmationGate' => 'on_approval',
            'termsDays' => 30,
            'grants' => [
                ['kind' => 'admission', 'role' => 'exhibitor', 'quantity' => 4],
            ],
            'priceDeclaration' => [
                'unitAmountNet' => '250.00',
                'taxClass' => 'standard',
                'display' => 'net',
            ],
            'quotaIds' => [$quota->id],
        ])
        ->assertRedirect();

    $type = RegistrationType::withoutBrandScope()->where('name', 'Exhibitor')->sole();

    expect($type->settlement)->toBe(RegistrationSettlement::Invoice)
        ->and($type->confirmation_gate)->toBe(ConfirmationGate::OnApproval)
        ->and($type->terms_days)->toBe(30)
        ->and($type->price_declaration?->unitAmountNet)->toBe('250.00')
        ->and($type->grants->toCollection()->first()->role)->toBe('exhibitor')
        ->and($type->grants->toCollection()->first()->quantity)->toBe(4)
        ->and($type->quotas()->withoutGlobalScope(BrandScope::class)->pluck('quotas.id')->all())
        ->toBe([$quota->id]);
});

it('refuses a priced settlement with no price declaration', function (): void {
    // ADR-0017: RequestSettlement would otherwise throw at submission time,
    // in front of a registrant, for a type saved weeks earlier.
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registration-types', [
            'brand_id' => $brand->id,
            'eventId' => $eventId,
            'name' => 'Broken',
            'visibility' => 'public',
            'approval' => 'none',
            'settlement' => 'invoice',
            'confirmationGate' => 'on_approval',
            'termsDays' => 14,
            'grants' => [],
        ])
        ->assertSessionHasErrors('priceDeclaration');

    expect(RegistrationType::withoutBrandScope()->where('name', 'Broken')->exists())->toBeFalse();
});

it('refuses a free type that carries a price', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registration-types', [
            'brand_id' => $brand->id,
            'eventId' => $eventId,
            'name' => 'Free but priced',
            'visibility' => 'public',
            'approval' => 'none',
            'settlement' => 'free',
            'confirmationGate' => 'on_submit',
            'termsDays' => 0,
            'grants' => [],
            'priceDeclaration' => [
                'unitAmountNet' => '10.00',
                'taxClass' => 'standard',
                'display' => 'gross',
            ],
        ])
        ->assertSessionHasErrors('priceDeclaration');
});

it('refuses an on_payment gate on a settlement nobody pays', function (): void {
    // Nothing would ever confirm such a registration; it would sit in
    // `submitted` with no way for anyone to notice why.
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registration-types', [
            'brand_id' => $brand->id,
            'eventId' => $eventId,
            'name' => 'Never confirms',
            'visibility' => 'public',
            'approval' => 'none',
            'settlement' => 'free',
            'confirmationGate' => 'on_payment',
            'termsDays' => 0,
            'grants' => [],
        ])
        ->assertSessionHasErrors('confirmationGate');
});

it('freezes the terms once a registration exists, but keeps name and quotas editable', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = RegistrationType::factory()->create([
        'event_id' => $eventId,
        'name' => 'Visitor',
        'settlement' => RegistrationSettlement::Free,
        'confirmation_gate' => ConfirmationGate::OnSubmit,
        'price_declaration' => null,
        'grants' => [],
    ]);
    Registration::factory()->create([
        'registration_type_id' => $type->id,
        'event_id' => $eventId,
    ]);

    // Created before the first admin-host request: that request runs in
    // operator context and leaves no resolved brand behind for a factory.
    $quota = Quota::factory()->create(['name' => 'Late release']);

    $frozen = [
        'eventId' => $eventId,
        'name' => 'Visitor',
        'visibility' => $type->visibility->value,
        'approval' => 'required',
        'settlement' => 'free',
        'confirmationGate' => 'on_submit',
        'termsDays' => $type->terms_days,
        'grants' => [],
    ];

    $this->actingAs($admin)
        ->put("http://admin.regtypes.test/admin/registration-types/{$type->id}", $frozen)
        ->assertSessionHasErrors('approval');

    $this->actingAs($admin)
        ->put("http://admin.regtypes.test/admin/registration-types/{$type->id}", [
            ...$frozen,
            'approval' => $type->approval->value,
            'name' => 'Visitor (day ticket)',
            'quotaIds' => [$quota->id],
        ])
        ->assertRedirect();

    expect($type->refresh()->name)->toBe('Visitor (day ticket)')
        ->and($type->quotas()->withoutGlobalScope(BrandScope::class)->count())->toBe(1);
});

it('edits everything freely while no one has registered', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = RegistrationType::factory()->create([
        'event_id' => $eventId,
        'settlement' => RegistrationSettlement::Free,
        'confirmation_gate' => ConfirmationGate::OnSubmit,
        'price_declaration' => null,
    ]);

    $this->actingAs($admin)
        ->put("http://admin.regtypes.test/admin/registration-types/{$type->id}", [
            'eventId' => $eventId,
            'name' => 'Now an invoice type',
            'visibility' => 'public',
            'approval' => 'required',
            'settlement' => 'invoice',
            'confirmationGate' => 'on_approval',
            'termsDays' => 21,
            'grants' => [['kind' => 'admission', 'role' => 'visitor', 'quantity' => 1]],
            'priceDeclaration' => [
                'unitAmountNet' => '99.00',
                'taxClass' => 'reduced',
                'display' => 'net',
            ],
        ])
        ->assertRedirect();

    expect($type->refresh()->settlement)->toBe(RegistrationSettlement::Invoice)
        ->and($type->price_declaration?->unitAmountNet)->toBe('99.00');
});

it('refuses a quota that belongs to another brand', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $otherBrandQuota = new Quota(['name' => 'Somebody else', 'capacity' => 10, 'consumed' => 0]);
    $otherBrandQuota->forceFill(['brand_id' => Brand::factory()->create()->id])->save();

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registration-types', [
            'brand_id' => $brand->id,
            'eventId' => $eventId,
            'name' => 'Borrowing',
            'visibility' => 'public',
            'approval' => 'none',
            'settlement' => 'free',
            'confirmationGate' => 'on_submit',
            'termsDays' => 0,
            'grants' => [],
            'quotaIds' => [$otherBrandQuota->id],
        ])
        ->assertSessionHasErrors('quotaIds');

    expect(RegistrationType::withoutBrandScope()->where('name', 'Borrowing')->exists())->toBeFalse();
});

it('lists quotas with the types drawing on them', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $quota = Quota::factory()->create(['name' => 'Seats', 'capacity' => 100, 'consumed' => 12]);
    $type = RegistrationType::factory()->create(['event_id' => $eventId, 'name' => 'Visitor']);
    $type->quotas()->attach($quota->id);

    $this->actingAs($admin)
        ->get('http://admin.regtypes.test/admin/quotas')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/quotas/Index')
            ->has('quotas.data', 1)
            ->where('quotas.data.0.remaining', 88)
            ->where('quotas.data.0.typeNames', ['Visitor']));
});

it('refuses to cut capacity below the places already taken', function (): void {
    $this->withBrand();
    [, $admin] = registrationTypeOperator();

    $quota = Quota::factory()->create(['name' => 'Seats', 'capacity' => 100, 'consumed' => 40]);

    $this->actingAs($admin)
        ->put("http://admin.regtypes.test/admin/quotas/{$quota->id}", [
            'name' => 'Seats',
            'capacity' => 30,
        ])
        ->assertSessionHasErrors('capacity');

    expect($quota->refresh()->capacity)->toBe(100);

    $this->actingAs($admin)
        ->put("http://admin.regtypes.test/admin/quotas/{$quota->id}", [
            'name' => 'Seats',
            'capacity' => 120,
        ])
        ->assertRedirect();

    expect($quota->refresh()->capacity)->toBe(120);
});

/**
 * #218 (#216 draft i): the sales window. Both bounds are optional, they are
 * instants (see the migration's docblock), and they deliberately do NOT
 * freeze with the terms — closing a sale early, or extending it by a day, is
 * an operational decision that reinterprets nobody's existing registration.
 */
it('saves a sales window and hands it back to the form as an instant', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = RegistrationType::factory()->create(['event_id' => $eventId]);

    $this->actingAs($admin)
        ->put("http://admin.regtypes.test/admin/registration-types/{$type->id}", [
            'eventId' => $eventId,
            'name' => $type->name,
            'visibility' => 'public',
            'approval' => 'none',
            'settlement' => 'free',
            'confirmationGate' => 'on_submit',
            'termsDays' => 14,
            'grants' => [],
            'salesStart' => '2026-10-01 18:00:00',
            'salesEnd' => '2026-10-08 18:00:00',
        ])
        ->assertRedirect();

    expect($type->refresh()->sales_start?->toIso8601String())->toBe('2026-10-01T18:00:00+00:00')
        ->and($type->sales_end?->toIso8601String())->toBe('2026-10-08T18:00:00+00:00');

    $this->actingAs($admin)
        ->get("http://admin.regtypes.test/admin/registration-types/{$type->id}/edit")
        ->assertInertia(fn (AssertableInertia $page) => $page
            // Instants, not wall-clock digits (#237): the page names the
            // reader's own zone, so nothing here has a clock to be read in.
            ->where('type.salesStart', '2026-10-01T18:00:00+00:00')
            ->where('type.salesEnd', '2026-10-08T18:00:00+00:00')
            ->missing('appTimezone'));
});

/**
 * #237: the form sent the `datetime-local` value through unchanged and the
 * backend read it in `config('app.timezone')` (UTC), so an operator in
 * Europe/Berlin who typed 10:17 got a window that opened at 12:17 on their
 * own clock — "Last Minute Ticket" was unbuyable at the minute it was meant
 * for. The browser now resolves its wall clock into an instant before
 * sending, which is the only form the server can store without guessing
 * whose clock it was (#202's pattern, `versionForm.ts`).
 */
it('stores an ISO instant with an offset as UTC rather than as wall-clock digits (#237)', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = RegistrationType::factory()->create(['event_id' => $eventId]);

    $this->actingAs($admin)
        ->put(
            "http://admin.regtypes.test/admin/registration-types/{$type->id}",
            registrationTypeWindowPayload($eventId, [
                // CEST, the operator's own clock — 10:17 in Berlin.
                'salesStart' => '2026-09-08T10:17:00+02:00',
                'salesEnd' => '2026-09-08T10:20:00+02:00',
            ]),
        )
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($type->refresh()->sales_start?->toIso8601String())->toBe('2026-09-08T08:17:00+00:00')
        ->and($type->sales_end?->toIso8601String())->toBe('2026-09-08T08:20:00+00:00');

    // And back out as an instant, so the browser renders it in the reader's
    // own zone (#208) instead of the form re-reading UTC digits as local.
    $this->actingAs($admin)
        ->get("http://admin.regtypes.test/admin/registration-types/{$type->id}/edit")
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('type.salesStart', '2026-09-08T08:17:00+00:00')
            ->where('type.salesEnd', '2026-09-08T08:20:00+00:00'));
});

it('still refuses an end before the start when both bounds are ISO instants (#237)', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = RegistrationType::factory()->create(['event_id' => $eventId]);

    $this->actingAs($admin)
        ->put(
            "http://admin.regtypes.test/admin/registration-types/{$type->id}",
            registrationTypeWindowPayload($eventId, [
                'salesStart' => '2026-09-08T10:20:00+02:00',
                'salesEnd' => '2026-09-08T10:17:00+02:00',
            ]),
        )
        ->assertSessionHasErrors('salesEnd');

    expect($type->refresh()->sales_start)->toBeNull();
});

it('refuses a sales window that ends before it starts', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registration-types', [
            'brand_id' => $brand->id,
            'eventId' => $eventId,
            'name' => 'Backwards window',
            'visibility' => 'public',
            'approval' => 'none',
            'settlement' => 'free',
            'confirmationGate' => 'on_submit',
            'termsDays' => 0,
            'grants' => [],
            'salesStart' => '2026-10-08 18:00:00',
            'salesEnd' => '2026-10-01 18:00:00',
        ])
        ->assertSessionHasErrors('salesEnd');

    expect(RegistrationType::withoutBrandScope()->where('name', 'Backwards window')->exists())->toBeFalse();
});

it('keeps the sales window editable once registrations exist', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = RegistrationType::factory()->create([
        'event_id' => $eventId,
        'settlement' => RegistrationSettlement::Free,
        'confirmation_gate' => ConfirmationGate::OnSubmit,
        'price_declaration' => null,
        'grants' => [],
    ]);
    Registration::factory()->create([
        'registration_type_id' => $type->id,
        'event_id' => $eventId,
    ]);

    $this->actingAs($admin)
        ->put("http://admin.regtypes.test/admin/registration-types/{$type->id}", [
            'eventId' => $eventId,
            'name' => $type->name,
            'visibility' => $type->visibility->value,
            'approval' => $type->approval->value,
            'settlement' => 'free',
            'confirmationGate' => 'on_submit',
            'termsDays' => $type->terms_days,
            'grants' => [],
            'salesEnd' => '2026-10-08 18:00:00',
        ])
        ->assertRedirect();

    expect($type->refresh()->sales_end?->toIso8601String())->toBe('2026-10-08T18:00:00+00:00');
});

/**
 * Fix round 1, finding 1: the payload the Vue form actually sends. `Edit.vue`
 * transforms on every submit and therefore always sends both keys, `null`
 * when the input is empty — so a `rules()` entry that drops the inferred
 * `nullable` breaks saving *any* type, not just a windowed one.
 *
 * @param  array<string, mixed>  $window
 */
function registrationTypeWindowPayload(string $eventId, array $window): array
{
    return [
        'eventId' => $eventId,
        'name' => 'Windowed',
        'visibility' => 'public',
        'approval' => 'none',
        'settlement' => 'free',
        'confirmationGate' => 'on_submit',
        'termsDays' => 14,
        'grants' => [],
        'quotaIds' => [],
        ...$window,
    ];
}

it('saves the form payload the admin page sends for every shape of window', function (array $window, ?string $expectedStart, ?string $expectedEnd): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = RegistrationType::factory()->create([
        'event_id' => $eventId,
        'sales_start' => '2026-01-01 00:00:00',
        'sales_end' => '2026-12-31 00:00:00',
    ]);

    $this->actingAs($admin)
        ->put(
            "http://admin.regtypes.test/admin/registration-types/{$type->id}",
            registrationTypeWindowPayload($eventId, $window),
        )
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($type->refresh()->sales_start?->toIso8601String())->toBe($expectedStart)
        ->and($type->sales_end?->toIso8601String())->toBe($expectedEnd);
})->with([
    'both null (an unwindowed type, and the way a window is cleared)' => [
        ['salesStart' => null, 'salesEnd' => null], null, null,
    ],
    'start only (the brief\'s own headline case: "sale starts <date>")' => [
        ['salesStart' => '2026-10-01 18:00:00', 'salesEnd' => null],
        '2026-10-01T18:00:00+00:00',
        null,
    ],
    'end only' => [
        ['salesStart' => null, 'salesEnd' => '2026-10-08 18:00:00'],
        null,
        '2026-10-08T18:00:00+00:00',
    ],
    'both set' => [
        ['salesStart' => '2026-10-01 18:00:00', 'salesEnd' => '2026-10-08 18:00:00'],
        '2026-10-01T18:00:00+00:00',
        '2026-10-08T18:00:00+00:00',
    ],
]);

it('still refuses an end before the start when the form sends both keys', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = RegistrationType::factory()->create(['event_id' => $eventId]);

    $this->actingAs($admin)
        ->put(
            "http://admin.regtypes.test/admin/registration-types/{$type->id}",
            registrationTypeWindowPayload($eventId, [
                'salesStart' => '2026-10-08 18:00:00',
                'salesEnd' => '2026-10-01 18:00:00',
            ]),
        )
        ->assertSessionHasErrors('salesEnd');

    expect($type->refresh()->sales_start)->toBeNull();
});

it('refuses a sales window that is not a date at all', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = RegistrationType::factory()->create(['event_id' => $eventId]);

    $this->actingAs($admin)
        ->put(
            "http://admin.regtypes.test/admin/registration-types/{$type->id}",
            registrationTypeWindowPayload($eventId, ['salesStart' => 'whenever', 'salesEnd' => null]),
        )
        ->assertSessionHasErrors('salesStart');
});

/**
 * A1: the console never said where a type is offered, so an operator who had
 * the shop in mind looked for it there and found nothing. Both screens now
 * name the event's public page and link to it — on the brand's own host,
 * because `route()` on the admin host would build an admin-host URL
 * (ADR-0029, `BrandUrl`).
 */
it('links the type console to the public event page a type is offered on', function (): void {
    $brand = $this->withBrand(); // TestCase gives the test brand the host `localhost`.
    $eventId = registrationTypeEvent($brand);
    [$operator, $admin] = registrationTypeOperator();
    $brand->forceFill(['operator_id' => $operator->getKey()])->save();

    $type = RegistrationType::factory()->create(['event_id' => $eventId, 'name' => 'Visitor']);

    $this->actingAs($admin)
        ->get('http://admin.regtypes.test/admin/registration-types')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/registration-types/Index')
            ->where('types.data.0.eventPageUrl', 'http://localhost/events/sxlan-2027'));

    $this->actingAs($admin)
        ->get("http://admin.regtypes.test/admin/registration-types/{$type->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/registration-types/Edit')
            ->where('eventPageUrl', 'http://localhost/events/sxlan-2027'));
});

it('reads the domains of only the brands whose types the page lists', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [$operator, $admin] = registrationTypeOperator();
    $brand->forceFill(['operator_id' => $operator->getKey()])->save();
    $idle = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'rt-idle']);

    RegistrationType::factory()->create(['event_id' => $eventId, 'name' => 'Visitor']);

    $bindings = [];
    DB::listen(function ($query) use (&$bindings): void {
        if (str_contains($query->sql, 'from "brand_domains" where "brand_id" in')) {
            $bindings = array_merge($bindings, $query->bindings);
        }
    });

    $this->actingAs($admin)
        ->get('http://admin.regtypes.test/admin/registration-types')
        ->assertOk();

    expect($bindings)->toContain((string) $brand->getKey())
        ->and($bindings)->not->toContain((string) $idle->getKey());
});

it('offers no event-page link while the event summary has not arrived', function (): void {
    // ADR-0004: the slug is Registration's own projection of Event's contract
    // event. Until it lands there is no page to point at, and the hint says so
    // rather than linking somewhere that 404s.
    $this->withBrand();
    [, $admin] = registrationTypeOperator();

    $type = RegistrationType::factory()->create(['name' => 'Visitor']);

    $this->actingAs($admin)
        ->get("http://admin.regtypes.test/admin/registration-types/{$type->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('eventPageUrl', null));

    // The list resolves name and slug for the events it shows in one pass;
    // a row whose summary has not arrived falls back to the raw ULID and
    // offers no link, rather than dying on a missing key.
    $this->actingAs($admin)
        ->get('http://admin.regtypes.test/admin/registration-types')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('types.data.0.eventName', $type->event_id)
            ->where('types.data.0.eventPageUrl', null));
});

it('shows a brand user only their brand\'s registration types and quota brands', function (): void {
    // #163: the type list, and the brand picker on the quota page, stop at
    // the brand user's own brand.
    [$operator] = registrationTypeOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'bu-a', 'name' => 'Brand A']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'bu-b', 'name' => 'Brand B']);
    RegistrationType::factory()->create(['brand_id' => $a->getKey(), 'event_id' => registrationTypeEvent($a), 'name' => 'Mine']);
    RegistrationType::factory()->create(['brand_id' => $b->getKey(), 'event_id' => registrationTypeEvent($b), 'name' => 'Theirs']);
    $user = brandConsoleUser($a, ['platform.access-admin', 'registration.manage-registration-types', 'registration.manage-quotas']);

    $this->actingAs($user)
        ->get('http://admin.regtypes.test/admin/registration-types')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('types.data', fn ($rows) => collect($rows)->pluck('name')->all() === ['Mine']));

    $this->actingAs($user)
        ->get('http://admin.regtypes.test/admin/quotas')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('brands', fn ($brands) => collect($brands)->pluck('name')->all() === ['Brand A']));
});

it('refuses a brand user creating registration types, entry conditions or quotas under a sibling brand', function (): void {
    [$operator] = registrationTypeOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'vb-a']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'vb-b']);
    $user = brandConsoleUser($a, [
        'platform.access-admin',
        'registration.manage-registration-types',
        'registration.manage-entry-conditions',
        'registration.manage-quotas',
    ]);

    foreach (['registration-types', 'entry-conditions', 'quotas'] as $path) {
        $this->actingAs($user)
            ->from("http://admin.regtypes.test/admin/{$path}")
            ->post("http://admin.regtypes.test/admin/{$path}", ['brand_id' => $b->getKey(), 'name' => 'Leak'])
            ->assertSessionHasErrors('brand_id');
    }
});

/**
 * #376: the editor keeps several new grant rows client-side and sends them in
 * one save. A row the operator has not filled in arrives with `role: ''`
 * (ConvertEmptyStringsToNull makes it null) and must fail on its own
 * `grants.N.role` key — the card maps that key to the row.
 */
it('saves three new grants in one request', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = RegistrationType::factory()->create(['event_id' => $eventId]);

    $this->actingAs($admin)
        ->put(
            "http://admin.regtypes.test/admin/registration-types/{$type->id}",
            registrationTypeWindowPayload($eventId, ['grants' => [
                ['kind' => 'admission', 'role' => 'visitor', 'quantity' => 1],
                ['kind' => 'admission', 'role' => 'exhibitor', 'quantity' => 2],
                ['kind' => 'admission', 'role' => 'crew', 'quantity' => 3],
            ]]),
        )
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($type->refresh()->grants->toCollection()->pluck('role')->all())->toBe(['visitor', 'exhibitor', 'crew']);
});

it('reports an incomplete new grant on its own row key', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();

    $type = RegistrationType::factory()->create(['event_id' => $eventId]);
    $before = $type->grants->toCollection()->pluck('role')->all();

    $this->actingAs($admin)
        ->put(
            "http://admin.regtypes.test/admin/registration-types/{$type->id}",
            registrationTypeWindowPayload($eventId, ['grants' => [
                ['kind' => 'admission', 'role' => 'visitor', 'quantity' => 1],
                ['kind' => 'admission', 'role' => '', 'quantity' => 1],
                ['kind' => 'admission', 'role' => 'crew', 'quantity' => 3],
            ]]),
        )
        ->assertSessionHasErrors(['grants.1.role']);

    expect($type->refresh()->grants->toCollection()->pluck('role')->all())->toBe($before);
});

it('shows a brand user only the registration types of their brand (#379)', function (): void {
    [$operator] = registrationTypeOperator();
    $own = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'own-379']);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other-379']);
    $ownEvent = registrationTypeEvent($own, 'Own 379');
    $otherEvent = registrationTypeEvent($other, 'Other 379');
    $ownType = RegistrationType::factory()->create(['brand_id' => $own->getKey(), 'event_id' => $ownEvent, 'name' => 'Own type']);
    $foreignType = RegistrationType::factory()->create(['brand_id' => $other->getKey(), 'event_id' => $otherEvent, 'name' => 'Foreign type']);

    $user = brandConsoleUser($own, ['platform.access-admin', 'registration.manage-registration-types']);

    foreach (['', '?brand=all', '?brand='.$other->getKey()] as $query) {
        $this->actingAs($user)
            ->get('http://admin.regtypes.test/admin/registration-types'.$query)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('types.data', fn ($rows) => collect($rows)->pluck('name')->all() === ['Own type']));
    }

    $this->actingAs($user)
        ->get("http://admin.regtypes.test/admin/registration-types/{$ownType->id}/edit")
        ->assertOk();
    $this->actingAs($user)
        ->get("http://admin.regtypes.test/admin/registration-types/{$foreignType->id}/edit")
        ->assertNotFound();
});

/**
 * D-SEL-01 (#379): the lists of this module default their brand (and event)
 * filter from the console selection; `all` clears it, an explicit value wins.
 * Two brands, SX31 with two events and Other with one, an operator admin.
 */
function registrationSelectionFixture(object $test): array
{
    [$operator, $admin] = registrationTypeOperator([
        'platform.access-admin',
        'registration.manage-registration-types',
        'registration.manage-entry-conditions',
        'registration.manage-quotas',
    ]);
    $sx31 = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sx31-379', 'name' => 'SX31']);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'other-379b', 'name' => 'Other']);
    $sxEvent = registrationTypeEvent($sx31, 'SX31 2027');
    $sxEvent2 = registrationTypeEvent($sx31, 'SX31 2028');
    $otherEvent = registrationTypeEvent($other, 'Other 2027');

    return [$admin, $sx31, $other, $sxEvent, $sxEvent2, $otherEvent];
}

it('defaults the registration types list to the console selection and lets it deviate', function (): void {
    [$admin, $sx31, $other, $sxEvent, $sxEvent2, $otherEvent] = registrationSelectionFixture($this);
    RegistrationType::factory()->create(['brand_id' => $sx31->getKey(), 'event_id' => $sxEvent, 'name' => 'SX31 Visitor']);
    RegistrationType::factory()->create(['brand_id' => $sx31->getKey(), 'event_id' => $sxEvent2, 'name' => 'SX31 Next']);
    RegistrationType::factory()->create(['brand_id' => $other->getKey(), 'event_id' => $otherEvent, 'name' => 'Other Visitor']);

    $url = 'http://admin.regtypes.test/admin/registration-types';

    $this->actingAs($admin)->withSession([ConsoleSelection::SESSION_BRAND => $sx31->getKey(), ConsoleSelection::SESSION_EVENT => null]);

    $this->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.brand', $sx31->getKey())
            ->where('filters.event', null)
            ->where('types.data', fn ($rows) => collect($rows)->pluck('name')->sort()->values()->all() === ['SX31 Next', 'SX31 Visitor']));

    $this->get($url.'?brand=all')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.brand', null)
            ->where('types.data', fn ($rows) => collect($rows)->pluck('name')->sort()->values()->all() === ['Other Visitor', 'SX31 Next', 'SX31 Visitor']));

    $this->get($url.'?brand='.$other->getKey())->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('types.data', fn ($rows) => collect($rows)->pluck('name')->all() === ['Other Visitor']));

    $this->get($url.'?event='.$sxEvent2)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('types.data', fn ($rows) => collect($rows)->pluck('name')->all() === ['SX31 Next']));
});

it('defaults the registration types list to the selected event and clears it with event=all', function (): void {
    [$admin, $sx31, $other, $sxEvent, $sxEvent2] = registrationSelectionFixture($this);
    RegistrationType::factory()->create(['brand_id' => $sx31->getKey(), 'event_id' => $sxEvent, 'name' => 'SX31 Visitor']);
    RegistrationType::factory()->create(['brand_id' => $sx31->getKey(), 'event_id' => $sxEvent2, 'name' => 'SX31 Next']);

    $this->actingAs($admin)->withSession([ConsoleSelection::SESSION_BRAND => $sx31->getKey(), ConsoleSelection::SESSION_EVENT => $sxEvent]);
    $url = 'http://admin.regtypes.test/admin/registration-types';

    $this->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.event', $sxEvent)
            ->where('types.data', fn ($rows) => collect($rows)->pluck('name')->all() === ['SX31 Visitor']));

    $this->get($url.'?event=all')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.event', null)
            ->where('types.data', fn ($rows) => collect($rows)->pluck('name')->sort()->values()->all() === ['SX31 Next', 'SX31 Visitor']));

    // An event of the selected brand is no default for another brand's list.
    $this->get($url.'?brand='.$other->getKey())->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('filters.event', null));
});

it('defaults the quotas list to the console selection and lets it deviate', function (): void {
    [$admin, $sx31, $other] = registrationSelectionFixture($this);
    Quota::factory()->create(['brand_id' => $sx31->getKey(), 'name' => 'SX31 Seats']);
    Quota::factory()->create(['brand_id' => $other->getKey(), 'name' => 'Other Seats']);
    $url = 'http://admin.regtypes.test/admin/quotas';

    $this->actingAs($admin)->withSession([ConsoleSelection::SESSION_BRAND => $sx31->getKey(), ConsoleSelection::SESSION_EVENT => null]);

    $this->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('quotas.data', fn ($rows) => collect($rows)->pluck('name')->all() === ['SX31 Seats']));
    $this->get($url.'?brand=all')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('quotas.data', fn ($rows) => collect($rows)->pluck('name')->sort()->values()->all() === ['Other Seats', 'SX31 Seats']));
    $this->get($url.'?brand='.$other->getKey())->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('quotas.data', fn ($rows) => collect($rows)->pluck('name')->all() === ['Other Seats']));
});

it('defaults the entry conditions list to the console selection, keeping event-less conditions under an event', function (): void {
    [$admin, $sx31, $other, $sxEvent, $sxEvent2] = registrationSelectionFixture($this);
    EntryCondition::factory()->create(['brand_id' => $sx31->getKey(), 'key' => 'sx-all', 'name' => 'SX31 any event', 'event_id' => null]);
    EntryCondition::factory()->create(['brand_id' => $sx31->getKey(), 'key' => 'sx-one', 'name' => 'SX31 2027 only', 'event_id' => $sxEvent]);
    EntryCondition::factory()->create(['brand_id' => $sx31->getKey(), 'key' => 'sx-two', 'name' => 'SX31 2028 only', 'event_id' => $sxEvent2]);
    EntryCondition::factory()->create(['brand_id' => $other->getKey(), 'key' => 'ot-all', 'name' => 'Other any event', 'event_id' => null]);
    $url = 'http://admin.regtypes.test/admin/entry-conditions';
    $sorted = fn ($rows) => collect($rows)->pluck('name')->sort()->values()->all();

    $this->actingAs($admin)->withSession([ConsoleSelection::SESSION_BRAND => $sx31->getKey(), ConsoleSelection::SESSION_EVENT => null]);

    $this->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('conditions.data', fn ($rows) => $sorted($rows) === ['SX31 2027 only', 'SX31 2028 only', 'SX31 any event']));
    $this->get($url.'?brand=all')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->count('conditions.data', 4));
    $this->get($url.'?brand='.$other->getKey())->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('conditions.data', fn ($rows) => $sorted($rows) === ['Other any event']));

    $this->get($url.'?event='.$sxEvent)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('conditions.data', fn ($rows) => $sorted($rows) === ['SX31 2027 only', 'SX31 any event'])
            ->where('events', fn ($events) => collect($events)->pluck('name')->sort()->values()->all() === ['SX31 2027', 'SX31 2028']));

    $this->withSession([ConsoleSelection::SESSION_BRAND => $sx31->getKey(), ConsoleSelection::SESSION_EVENT => $sxEvent2]);
    $this->get($url)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('conditions.data', fn ($rows) => $sorted($rows) === ['SX31 2028 only', 'SX31 any event']));
    $this->get($url.'?event=all')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->count('conditions.data', 3));
});

/**
 * #405: the list reads by event, newest first, then by name. Two events whose
 * start order differs from the order of the type names, and one type whose
 * event summary never arrived (it sorts last whichever way).
 */
function registrationTypeSortFixture(Brand $brand): array
{
    [$operator, $admin] = registrationTypeOperator();
    $brand->forceFill(['operator_id' => $operator->getKey()])->save();

    $early = registrationTypeEvent($brand, 'Early');
    $late = registrationTypeEvent($brand, 'Late');
    EventSummary::withoutBrandScope()->where('event_id', $early)->update(['starts_at' => '2027-01-10 18:00:00', 'slug' => 'early']);
    EventSummary::withoutBrandScope()->where('event_id', $late)->update(['starts_at' => '2028-01-10 18:00:00', 'slug' => 'late']);

    RegistrationType::factory()->create(['event_id' => $early, 'name' => 'Alpha']);
    RegistrationType::factory()->create(['event_id' => $early, 'name' => 'Beta']);
    RegistrationType::factory()->create(['event_id' => $late, 'name' => 'Zulu']);
    RegistrationType::factory()->create(['event_id' => $late, 'name' => 'Yankee']);
    RegistrationType::factory()->create(['event_id' => (string) Str::ulid(), 'name' => 'Orphan']);

    return [$admin];
}

it('lists registration types newest event first, then by name, with event-less types last', function (): void {
    [$admin] = registrationTypeSortFixture($this->withBrand());

    $this->actingAs($admin)
        ->get('http://admin.regtypes.test/admin/registration-types')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('types.data', fn ($rows) => collect($rows)->pluck('name')->all() === ['Yankee', 'Zulu', 'Alpha', 'Beta', 'Orphan']));
});

it('sorts registration types by event ascending on request, event-less types still last', function (): void {
    [$admin] = registrationTypeSortFixture($this->withBrand());

    $this->actingAs($admin)
        ->get('http://admin.regtypes.test/admin/registration-types?sort=event&dir=asc')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('types.data', fn ($rows) => collect($rows)->pluck('name')->all() === ['Alpha', 'Beta', 'Yankee', 'Zulu', 'Orphan']));
});

it('refuses an add-on that grants a ticket, and keeps an add-on with only a seat (#821)', function (): void {
    $brand = $this->withBrand();
    $eventId = registrationTypeEvent($brand);
    [, $admin] = registrationTypeOperator();
    $payload = fn (string $name, array $grants): array => [
        'brand_id' => $brand->id, 'eventId' => $eventId, 'name' => $name, 'visibility' => 'public', 'approval' => 'none',
        'settlement' => 'free', 'confirmationGate' => 'on_submit', 'termsDays' => 14, 'grants' => $grants, 'isAddOn' => true,
    ];

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registration-types', $payload('Ticket extra', [['kind' => 'admission', 'role' => 'participant', 'quantity' => 1]]))
        ->assertSessionHasErrors('isAddOn');

    $this->actingAs($admin)
        ->post('http://admin.regtypes.test/admin/registration-types', $payload('Merch extra', [['kind' => 'resource_claim', 'role' => 'mug', 'quantity' => 1]]))
        ->assertSessionHasNoErrors();

    expect(RegistrationType::withoutBrandScope()->where('name', 'Ticket extra')->exists())->toBeFalse()
        ->and(RegistrationType::withoutBrandScope()->where('name', 'Merch extra')->value('is_addon'))->toBeTrue();
});
