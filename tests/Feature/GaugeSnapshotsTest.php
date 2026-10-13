<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Konventix\Platform\Observability\GaugeSnapshots;

it('returns no rows until a snapshot exists and serves the stored rows afterwards', function (): void {
    $snapshots = new GaugeSnapshots;
    $computed = 0;
    $snapshots->define('probe', function () use (&$computed): array {
        $computed++;

        return ['probe_gauge' => [[3.0, ['sxlan']]]];
    });
    $reader = $snapshots->reader('probe', 'probe_gauge');

    expect($reader())->toBe([]);

    $snapshots->refresh('probe');

    expect($reader())->toBe([[3.0, ['sxlan']]])
        ->and($reader())->toBe([[3.0, ['sxlan']]])
        ->and($computed)->toBe(1);
});

it('keeps one failing group from blocking the others and exits non-zero', function (): void {
    $snapshots = app(GaugeSnapshots::class);
    $snapshots->define('boom', fn () => throw new RuntimeException('x'));
    $snapshots->define('fine', fn (): array => ['fine_gauge' => [[1.0, []]]]);

    $this->artisan('metrics:snapshot')->assertExitCode(1);

    expect($snapshots->reader('fine', 'fine_gauge')())->toBe([[1.0, []]]);
});

it('schedules the snapshot on one server without overlap', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($e): bool => str_contains((string) $e->command, 'metrics:snapshot'));

    expect($event)->not->toBeNull()
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue();
});

it('scrapes a module gauge only after the snapshot ran', function (): void {
    $brand = $this->withBrand();
    config()->set('health.endpoint_secret', 'metrics-test-secret');
    $scrape = fn (): string => $this->withHeader('Authorization', 'Bearer metrics-test-secret')->get('/metrics')->assertOk()->getContent();

    expect($scrape())->not->toContain('konventix_payments_pending{brand="'.$brand->slug.'"}');

    $this->artisan('metrics:snapshot');

    expect($scrape())->toContain('konventix_payments_pending{brand="'.$brand->slug.'"} 0');
});
