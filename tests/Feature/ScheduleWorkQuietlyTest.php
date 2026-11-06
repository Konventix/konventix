<?php

declare(strict_types=1);

use App\Console\Commands\ScheduleWorkQuietly;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;

/**
 * `schedule:work` streams the child `schedule:run`'s stdout and stderr into
 * one stream, so its "Running [...]" console line glues itself to the JSON
 * error record the child writes and the record stops being parseable in
 * VictoriaLogs (5,232 such lines a day on dev). The application's own
 * konventix:schedule-work runs the child quietly; the structured schedule.task
 * records replace the console lines (ADR-0059).
 */
it('registers the quiet worker under its own name and leaves the framework command alone', function (): void {
    $commands = Artisan::all();

    expect($commands['konventix:schedule-work'])->toBeInstanceOf(ScheduleWorkQuietly::class)
        ->and($commands['schedule:work'])->not->toBeInstanceOf(ScheduleWorkQuietly::class);
});

it('runs schedule:run with --quiet and keeps the whisper and output-file options', function (): void {
    expect(ScheduleWorkQuietly::scheduleRunCommand(whisper: false, runOutputFile: null))
        ->toEndWith("'artisan' schedule:run --quiet")
        ->and(ScheduleWorkQuietly::scheduleRunCommand(whisper: true, runOutputFile: '/tmp/out.log'))
        ->toContain('schedule:run --quiet --whisper')
        ->toContain(">> '/tmp/out.log' 2>&1");
});

/**
 * #712: a hard-killed scheduler leaves its withoutOverlapping() mutexes
 * behind; the one scheduler pod (chart: replicas 1, Recreate) clears them on
 * start, so a stale lock never silences a task until it expires.
 */
it('clears stale overlap locks when the scheduler starts', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($e) => $e->withoutOverlapping && str_contains((string) $e->command, 'commerce:expire-carts'));

    expect($event)->not->toBeNull();

    $event->mutex->create($event);
    expect($event->mutex->exists($event))->toBeTrue();

    $command = Artisan::all()['konventix:schedule-work'];
    $command->clearStaleLocks();

    expect($event->mutex->exists($event))->toBeFalse();
});

it('calls the lock clearing before the work loop', function (): void {
    $source = (string) file_get_contents((new ReflectionClass(ScheduleWorkQuietly::class))->getFileName());

    expect(strpos($source, '$this->clearStaleLocks();'))->toBeLessThan(strpos($source, '$this->work('));
});

/**
 * #712: every withoutOverlapping() task needs an explicit lifetime. The
 * framework default is 1440 minutes, so one killed run silenced a minute-tick
 * for a day.
 */
it('gives every overlap-protected scheduled task an explicit expiry below the 24 h default', function (): void {
    $guarded = collect(app(Schedule::class)->events())->filter(fn ($e) => $e->withoutOverlapping);

    expect($guarded)->not->toBeEmpty();

    $offenders = $guarded
        ->filter(fn ($e) => $e->expiresAt >= 1440)
        ->map(fn ($e) => (string) $e->command)
        ->values()
        ->all();

    expect($offenders)->toBe([]);
});
