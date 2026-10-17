<?php

declare(strict_types=1);

use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Log;

it('sends every scheduled command\'s output to the scheduler process stderr', function (): void {
    $events = app(Schedule::class)->events();

    $commands = array_filter($events, fn ($event): bool => ! $event instanceof CallbackEvent);

    expect($commands)->not->toBeEmpty();

    foreach ($commands as $event) {
        expect($event->output)->toBe('/dev/stderr')
            ->and($event->shouldAppendOutput)->toBeTrue()
            ->and($event->buildCommand())->toContain(">> '/dev/stderr' 2>&1");
    }
});

it('logs a finished scheduled task at info so LOG_LEVEL=info keeps it', function (): void {
    Log::spy();

    $event = app(Schedule::class)->events()[0];
    event(new ScheduledTaskFinished($event, 0.1));

    Log::shouldHaveReceived('info')->with('schedule.task', Mockery::type('array'))->once();
    Log::shouldNotHaveReceived('debug');
});
