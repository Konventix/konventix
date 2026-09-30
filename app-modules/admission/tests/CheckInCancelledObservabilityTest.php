<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\CancelCheckIn;
use Konventix\Admission\Models\Admission;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandSlugs;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;

function cancelObservabilityRendered(): string
{
    return (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());
}

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->lane = entranceTestLane();
    $this->admission = Admission::factory()->create(['event_id' => $this->lane['eventId'], 'holder_user_id' => (string) Str::ulid()]);
    $this->travelTo(CarbonImmutable::parse('2026-10-16 12:30:00', 'UTC'));
});

it('counts a cancelled check-in once per brand and nothing for a refusal', function (): void {
    $slug = BrandSlugs::of($this->brand->id);
    $checkIn = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00');
    $tooLate = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00');

    app(CancelCheckIn::class)->handle($this->lane['device'], cancelTestItem($checkIn, '2026-10-16T10:01:00+00:00'));
    app(CancelCheckIn::class)->handle($this->lane['device'], cancelTestItem($tooLate, '2026-10-16T11:00:00+00:00'));

    // Derivation: one cancelled, one refused `too_late` => 1.
    expect(cancelObservabilityRendered())->toContain('konventix_admission_check_ins_cancelled_total{brand="'.$slug.'"} 1');
});

it('writes an audit entry naming the admission, the device and the crew member', function (): void {
    $operator = User::factory()->create();
    $checkIn = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00');

    app(CancelCheckIn::class)->handle($this->lane['device'], cancelTestItem($checkIn, '2026-10-16T10:01:00+00:00', ['operator_user_id' => $operator->id]));

    $entry = AuditLogEntry::query()->where('action', 'admission.check-in-cancelled')->firstOrFail();
    expect($entry->subject_id)->toBe($this->admission->id)
        ->and($entry->actor_user_id)->toBe($operator->id)
        ->and($entry->context['device_id'])->toBe($this->lane['device']->id)
        ->and($entry->context['check_in_id'])->toBe($checkIn->id)
        ->and($entry->context['remains_checked_in'])->toBeFalse();
});

it('counts a replayed cancellation once', function (): void {
    $slug = BrandSlugs::of($this->brand->id);
    $checkIn = cancelTestCheckIn($this->lane, $this->admission, '2026-10-16T10:00:00+00:00');
    $item = cancelTestItem($checkIn, '2026-10-16T10:01:00+00:00');

    app(CancelCheckIn::class)->handle($this->lane['device'], $item);
    app(CancelCheckIn::class)->handle($this->lane['device'], $item);

    // Derivation: the second call replays the same client_cancel_id and returns the first answer without a new event => 1.
    expect(cancelObservabilityRendered())->toContain('konventix_admission_check_ins_cancelled_total{brand="'.$slug.'"} 1');
});
