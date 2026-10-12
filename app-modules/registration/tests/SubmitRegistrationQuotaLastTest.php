<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Registration\Actions\SubmitRegistration;
use Konventix\Registration\Events\QuotaExhausted;
use Konventix\Registration\Events\RegistrationSubmitted;
use Konventix\Registration\Exceptions\QuotaExhaustedException;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * #454: the quota is consumed last, by one conditional UPDATE, so its row
 * lock is held only until the commit instead of across the whole submit.
 */
it('writes the quota only after the registration is inserted', function (): void {
    Event::fake([QuotaExhausted::class]);
    $this->withBrand();

    $quota = Quota::factory()->withCapacity(5)->create();
    $type = RegistrationType::factory()->create();
    $type->quotas()->attach($quota);

    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = strtolower($query->sql);
    });

    app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), emptySubmission());

    $insert = array_key_first(array_filter($statements, fn (string $sql): bool => str_starts_with($sql, 'insert into "registrations"')));
    $update = array_key_first(array_filter($statements, fn (string $sql): bool => str_starts_with($sql, 'update "quotas"')));

    expect($insert)->not->toBeNull()
        ->and($update)->not->toBeNull()
        ->and($update)->toBeGreaterThan($insert)
        ->and(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'for update') && str_contains($sql, '"quotas"')))->toBeEmpty()
        ->and($quota->fresh()->consumed)->toBe(1);
});

it('rolls everything back when the quota runs out between the read and the update', function (): void {
    Event::fake([QuotaExhausted::class]);
    $this->withBrand();

    $quota = Quota::factory()->withCapacity(3)->create();
    $type = RegistrationType::factory()->create();
    $type->quotas()->attach($quota);

    // A concurrent buyer takes the last units after the guard's plain read.
    Event::listen(RegistrationSubmitted::class, function () use ($quota): void {
        Quota::withoutBrandScope()->whereKey($quota->id)->update(['consumed' => 3]);
    });

    expect(fn () => app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), emptySubmission()))
        ->toThrow(QuotaExhaustedException::class);

    // The simulated rival's bump lived inside the rolled-back transaction
    // too, so the ledger is back at what it was before the attempt.
    expect(Registration::count())->toBe(0)
        ->and($quota->fresh()->consumed)->toBe(0);

    Event::assertNotDispatched(QuotaExhausted::class);
});

it('leaves the first quota untouched when the second one refuses', function (): void {
    Event::fake([QuotaExhausted::class]);
    $this->withBrand();

    $first = Quota::factory()->withCapacity(5)->create();
    $second = Quota::factory()->withCapacity(5)->create();
    $type = RegistrationType::factory()->create();
    $type->quotas()->attach([$first->id, $second->id]);

    // Whichever sorts last is the one that fills up under our feet.
    $ids = collect([$first->id, $second->id])->sort()->values();
    $lastId = $ids->last();
    $firstId = $ids->first();

    Event::listen(RegistrationSubmitted::class, function () use ($lastId): void {
        Quota::withoutBrandScope()->whereKey($lastId)->update(['consumed' => 5]);
    });

    $updated = [];
    DB::listen(function (QueryExecuted $query) use (&$updated): void {
        if (str_starts_with(strtolower($query->sql), 'update "quotas" set "consumed" =')) {
            $updated = [...$updated, ...array_filter($query->bindings, is_string(...))];
        }
    });

    expect(fn () => app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), emptySubmission()))
        ->toThrow(QuotaExhaustedException::class);

    expect(Registration::count())->toBe(0)
        ->and(Quota::withoutBrandScope()->find($firstId)->consumed)->toBe(0)
        ->and(Quota::withoutBrandScope()->find($lastId)->consumed)->toBe(0)
        // The first quota's UPDATE did run (and was rolled back).
        ->and($updated)->toContain($firstId);
});

it('reports "Only N left" when the update is refused but some units remain', function (): void {
    Event::fake([QuotaExhausted::class]);
    $this->withBrand();

    $quota = Quota::factory()->withCapacity(10)->create();
    $type = RegistrationType::factory()->create(['max_quantity_per_registration' => 5]);
    $type->quotas()->attach($quota);

    Event::listen(RegistrationSubmitted::class, function () use ($quota): void {
        Quota::withoutBrandScope()->whereKey($quota->id)->update(['consumed' => 9]);
    });

    expect(fn () => app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), quantitySubmission(2)))
        ->toThrow(ValidationException::class, 'Only 1 left');

    expect(Registration::count())->toBe(0)
        ->and($quota->fresh()->consumed)->toBe(0);
});

it('refuses a single unit on a sold-out quota before doing any write', function (): void {
    $this->withBrand();

    $quota = Quota::factory()->exhausted()->create();
    $type = RegistrationType::factory()->create();
    $type->quotas()->attach($quota);

    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^(insert|update|delete)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    expect(fn () => app(SubmitRegistration::class)->handle($type, (string) Str::ulid(), emptySubmission()))
        ->toThrow(QuotaExhaustedException::class);

    expect($writes)->toBeEmpty();
});
