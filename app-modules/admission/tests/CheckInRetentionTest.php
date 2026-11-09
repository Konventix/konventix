<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Admission\Listeners\PruneCheckIns;
use Konventix\Admission\Listeners\PruneEventPresence;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\EventPresence;
use Konventix\Compliance\Events\RetentionPeriodElapsed;
use Konventix\Compliance\Retention\RetentionCategoryRegistry;

/**
 * #699: check-ins and presence rows of a concluded event go on the event's
 * clock, and only that event's. A rule has to exist before the sweep emits.
 */
function admissionRetentionSignal(string $category, ?string $eventId): RetentionPeriodElapsed
{
    return new RetentionPeriodElapsed(
        ruleId: (string) Str::ulid(),
        brandId: null,
        dataCategory: $category,
        cutoffAt: now()->toIso8601String(),
        eventId: $eventId,
    );
}

it('deletes the check-ins of that event only', function (): void {
    $this->withBrand();

    $eventId = (string) Str::ulid();
    $admission = Admission::factory()->create(['event_id' => $eventId]);
    $otherAdmission = Admission::factory()->create();

    CheckIn::factory()->count(2)->create(['admission_id' => $admission->id]);
    CheckIn::factory()->rejected('unknown_code')->create(['admission_id' => $admission->id]);
    $kept = CheckIn::factory()->create(['admission_id' => $otherAdmission->id]);

    app(PruneCheckIns::class)->handle(admissionRetentionSignal(PruneCheckIns::CATEGORY, $eventId));

    expect(CheckIn::withoutBrandScope()->count())->toBe(1)
        ->and(CheckIn::withoutBrandScope()->first()->getKey())->toBe($kept->getKey())
        // The admission (the ticket) is not a check-in and stays.
        ->and(Admission::withoutBrandScope()->count())->toBe(2);
});

it('leaves check-ins alone for a signal without an event or of another category', function (): void {
    $this->withBrand();

    $eventId = (string) Str::ulid();
    $admission = Admission::factory()->create(['event_id' => $eventId]);
    CheckIn::factory()->create(['admission_id' => $admission->id]);

    app(PruneCheckIns::class)->handle(admissionRetentionSignal(PruneCheckIns::CATEGORY, null));
    app(PruneCheckIns::class)->handle(admissionRetentionSignal(PruneEventPresence::CATEGORY, $eventId));

    expect(CheckIn::withoutBrandScope()->count())->toBe(1)
        ->and(app(PruneCheckIns::class)->countFor(admissionRetentionSignal(PruneCheckIns::CATEGORY, null)))->toBe([]);
});

it('counts check-ins per brand and deletes nothing doing it', function (): void {
    $brand = $this->withBrand();

    $eventId = (string) Str::ulid();
    $admission = Admission::factory()->create(['event_id' => $eventId]);
    CheckIn::factory()->count(3)->create(['admission_id' => $admission->id]);

    expect(app(PruneCheckIns::class)->countFor(admissionRetentionSignal(PruneCheckIns::CATEGORY, $eventId)))
        ->toBe([$brand->getKey() => 3])
        ->and(CheckIn::withoutBrandScope()->count())->toBe(3);
});

it('deletes the presence rows of that event and counts them first', function (): void {
    $brand = $this->withBrand();

    $eventId = (string) Str::ulid();
    EventPresence::factory()->count(2)->create(['event_id' => $eventId]);
    EventPresence::factory()->create();

    expect(app(PruneEventPresence::class)->countFor(admissionRetentionSignal(PruneEventPresence::CATEGORY, $eventId)))
        ->toBe([$brand->getKey() => 2])
        ->and(EventPresence::withoutBrandScope()->count())->toBe(3);

    app(PruneEventPresence::class)->handle(admissionRetentionSignal(PruneEventPresence::CATEGORY, $eventId));

    expect(EventPresence::withoutBrandScope()->count())->toBe(1);
});

it('registers both categories on the event clock with a counter', function (): void {
    $registry = app(RetentionCategoryRegistry::class);

    expect($registry->has(PruneCheckIns::CATEGORY))->toBeTrue()
        ->and($registry->counterOf(PruneCheckIns::CATEGORY))->toBe(PruneCheckIns::class)
        ->and($registry->has(PruneEventPresence::CATEGORY))->toBeTrue()
        ->and($registry->counterOf(PruneEventPresence::CATEGORY))->toBe(PruneEventPresence::class);
});
