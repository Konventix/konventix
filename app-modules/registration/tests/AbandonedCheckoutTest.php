<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Registration\Actions\PurgeAbandonedRegistrations;
use Konventix\Registration\Enums\CartHoldEnded;
use Konventix\Registration\Enums\PaymentStatus;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Events\RegistrationPurged;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Models\WaitlistEntry;
use Konventix\Registration\Queries\EventRegistrationStatsQuery;
use Spatie\Permission\PermissionRegistrar;

/**
 * D-CHK-05 / D-CHK-06: a checkout a cart hold ended before anybody paid is
 * hidden from lists and figures, and deleted after thirty days — but only
 * ever that, never a registration that was confirmed, paid or invoiced.
 */
function abandonedAdminOperator(): User
{
    $permissions = ['platform.access-admin', 'registration.view-registrations'];
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.regs.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Operator Admin', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return $admin;
}

it('hides abandoned checkouts from the console list unless the filter asks for them', function (): void {
    $admin = abandonedAdminOperator();
    $this->withBrand();
    $type = RegistrationType::factory()->create();

    $live = Registration::factory()->forType($type)->create();
    $operatorCancelled = Registration::factory()->forType($type)->cancelled()->create();
    $expired = Registration::factory()->forType($type)->abandonedCheckout(CartHoldEnded::Expired)->create();
    $removed = Registration::factory()->forType($type)->abandonedCheckout(CartHoldEnded::Removed)->create();

    $this->actingAs($admin)
        ->get('http://admin.regs.test/admin/registrations')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('registrations.data', 2)
            ->where('registrations.data', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all()
                === collect([$live->id, $operatorCancelled->id])->sort()->values()->all()));

    $this->actingAs($admin)
        ->get('http://admin.regs.test/admin/registrations?checkout=abandoned')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('registrations.data', 2)
            ->where('registrations.data', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all()
                === collect([$expired->id, $removed->id])->sort()->values()->all())
            ->where('filters.checkout', 'abandoned'));
});

it('does not hide a cart-ended registration that was paid, confirmed or invoiced', function (): void {
    $admin = abandonedAdminOperator();
    $this->withBrand();
    $type = RegistrationType::factory()->create();

    $paid = Registration::factory()->forType($type)->abandonedCheckout()->create(['payment_status' => PaymentStatus::Paid]);
    $wasConfirmed = Registration::factory()->forType($type)->abandonedCheckout()->create(['confirmed_at' => now()->subDay()]);
    $invoiced = Registration::factory()->forType($type)->abandonedCheckout()->create(['invoiced_at' => now()->subDay()]);

    $this->actingAs($admin)
        ->get('http://admin.regs.test/admin/registrations')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('registrations.data', 3));

    expect(Registration::withoutBrandScope()->abandonedCheckout()->count())->toBe(0)
        ->and([$paid->id, $wasConfirmed->id, $invoiced->id])->toHaveCount(3);
});

it('hides abandoned checkouts from the registrant\'s own list but still finds one by id', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $type = RegistrationType::factory()->create();

    $live = Registration::factory()->forType($type)->forRegistrant($user->id)->create();
    $abandoned = Registration::factory()->forType($type)->forRegistrant($user->id)->abandonedCheckout()->create();

    $this->actingAs($user)
        ->get('/my/registrations?show=all')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('registrations', 1)
            ->where('registrations.0.id', $live->id)
            ->where('cancelledCount', 0));

    $this->actingAs($user)->get('/my/registrations/'.$abandoned->id)->assertOk();
});

it('does not count abandoned checkouts as cancelled in the event figures', function (): void {
    $this->withBrand();
    $type = RegistrationType::factory()->create();

    Registration::factory()->forType($type)->cancelled()->create();
    Registration::factory()->forType($type)->abandonedCheckout()->create();
    Registration::factory()->forType($type)->abandonedCheckout(CartHoldEnded::Removed)->create();

    $rows = app(ActionDispatcher::class)->as(Actor::system('test'))
        ->query(EventRegistrationStatsQuery::class, $type->event_id)
        ->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->status)->toBe(RegistrationStatus::Cancelled);
});

it('purges abandoned checkouts older than thirty days and announces each one', function (): void {
    $this->withBrand();
    $type = RegistrationType::factory()->create();
    Event::fake([RegistrationPurged::class]);

    $old = Registration::factory()->forType($type)->abandonedCheckout(CartHoldEnded::Expired, now()->subDays(31))->create();
    $oldRemoved = Registration::factory()->forType($type)->abandonedCheckout(CartHoldEnded::Removed, now()->subDays(45))->create();
    $recent = Registration::factory()->forType($type)->abandonedCheckout(CartHoldEnded::Expired, now()->subDays(29))->create();
    $waitlist = WaitlistEntry::factory()->forType($type)->create(['converted_registration_id' => $old->id]);

    $this->artisan('registration:purge-abandoned')->assertSuccessful();

    expect(Registration::withoutBrandScope()->whereKey([$old->id, $oldRemoved->id])->count())->toBe(0)
        ->and(Registration::withoutBrandScope()->whereKey($recent->id)->exists())->toBeTrue()
        ->and($waitlist->fresh()->converted_registration_id)->toBeNull();

    Event::assertDispatchedTimes(RegistrationPurged::class, 2);
    Event::assertDispatched(RegistrationPurged::class, fn (RegistrationPurged $event): bool => $event->registrationId === $old->id
        && $event->brandId === $old->brand_id
        && $event->eventId === $old->event_id
        && $event->purgedAt !== '');
});

it('never purges a registration that was ever confirmed, paid, invoiced or cancelled by a person', function (): void {
    $this->withBrand();
    $type = RegistrationType::factory()->create();
    Event::fake([RegistrationPurged::class]);
    $long = now()->subDays(90);

    $kept = [
        'confirmed' => Registration::factory()->forType($type)->abandonedCheckout(CartHoldEnded::Expired, $long)->create(['confirmed_at' => $long]),
        'paid' => Registration::factory()->forType($type)->abandonedCheckout(CartHoldEnded::Expired, $long)->create(['payment_status' => PaymentStatus::Paid]),
        'overdue' => Registration::factory()->forType($type)->abandonedCheckout(CartHoldEnded::Expired, $long)->create(['payment_status' => PaymentStatus::Overdue]),
        'invoiced' => Registration::factory()->forType($type)->abandonedCheckout(CartHoldEnded::Expired, $long)->create(['invoiced_at' => $long]),
        'operator' => Registration::factory()->forType($type)->cancelled()->create(['cancelled_at' => $long]),
        'registrant' => Registration::factory()->forType($type)->cancelled()->create(['cancelled_at' => $long, 'reason_code' => 'registrant-withdrew']),
        'confirmed-and-live' => Registration::factory()->forType($type)->confirmed()->create(),
        'submitted' => Registration::factory()->forType($type)->create(['submitted_at' => $long]),
    ];

    expect(app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(PurgeAbandonedRegistrations::class))->toBe(0);

    foreach ($kept as $label => $registration) {
        expect(Registration::withoutBrandScope()->whereKey($registration->id)->exists())->toBeTrue($label);
    }

    Event::assertNotDispatched(RegistrationPurged::class);
});

it('is idempotent: a second run purges nothing', function (): void {
    $this->withBrand();
    Registration::factory()->abandonedCheckout(CartHoldEnded::Expired, now()->subDays(40))->create();
    $dispatcher = app(ActionDispatcher::class)->as(Actor::system('test'));

    expect($dispatcher->dispatch(PurgeAbandonedRegistrations::class))->toBe(1)
        ->and($dispatcher->dispatch(PurgeAbandonedRegistrations::class))->toBe(0);
});

it('refuses PurgeAbandonedRegistrations to a person, audited', function (): void {
    $this->withBrand();
    $old = Registration::factory()->abandonedCheckout(CartHoldEnded::Expired, now()->subDays(40))->create();

    registrationAssertDenied(PurgeAbandonedRegistrations::class);

    expect(Registration::withoutBrandScope()->whereKey($old->id)->exists())->toBeTrue();
});

it('schedules registration:purge-abandoned daily', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'registration:purge-abandoned'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('40 3 * * *')
        ->and(Str::contains((string) $event->command, 'registration:purge-abandoned'))->toBeTrue();
});
