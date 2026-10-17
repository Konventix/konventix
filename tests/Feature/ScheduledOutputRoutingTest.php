<?php

declare(strict_types=1);

use App\Providers\ObservabilityServiceProvider;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;

it('sends every scheduled command\'s output to the container log when PID 1\'s stderr is writable', function (): void {
    $target = ObservabilityServiceProvider::scheduledOutputTarget();
    $events = app(Schedule::class)->events();

    $commands = array_filter($events, fn ($event): bool => ! $event instanceof CallbackEvent);

    expect($commands)->not->toBeEmpty();

    foreach ($commands as $event) {
        if ($target === null) {
            expect($event->output)->toBe($event->getDefaultOutput());

            continue;
        }

        expect($target)->toBe('/proc/1/fd/2')
            ->and($event->output)->toBe($target)
            ->and($event->shouldAppendOutput)->toBeTrue()
            ->and($event->buildCommand())->toContain(">> '/proc/1/fd/2' 2>&1");
    }
});

it('leaves events untouched when there is no writable target', function (): void {
    $event = (new Schedule)->exec('echo hello');

    ObservabilityServiceProvider::routeEventsTo([$event], null);

    expect($event->output)->toBe($event->getDefaultOutput());
});

it('lands a scheduled command\'s output in the routed target when the event really runs', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'sched-out-');

    try {
        $event = (new Schedule)->exec('echo SCHEDULED-COMMAND-RECORD >&2');

        ObservabilityServiceProvider::routeEventsTo([$event], $file);
        $event->run(app());

        expect(file_get_contents($file))->toContain('SCHEDULED-COMMAND-RECORD');
    } finally {
        @unlink($file);
    }
});

it('logs a finished scheduled task at info so LOG_LEVEL=info keeps it', function (): void {
    Log::spy();

    $event = app(Schedule::class)->events()[0];
    event(new ScheduledTaskFinished($event, 0.1));

    Log::shouldHaveReceived('info')->with('schedule.task', Mockery::type('array'))->once();
    Log::shouldNotHaveReceived('debug');
});
