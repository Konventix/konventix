<?php

declare(strict_types=1);

use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\RunBackfill;

it('registers every allowlisted backfill command in a web worker', function (): void {
    $previous = [getenv('APP_RUNNING_IN_CONSOLE'), $_ENV['APP_RUNNING_IN_CONSOLE'] ?? null, $_SERVER['APP_RUNNING_IN_CONSOLE'] ?? null];
    putenv('APP_RUNNING_IN_CONSOLE=false');
    $_ENV['APP_RUNNING_IN_CONSOLE'] = $_SERVER['APP_RUNNING_IN_CONSOLE'] = 'false';

    // Command registrations are static: drop the ones the test app's own boot left behind.
    Artisan::forgetBootstrappers();

    try {
        $web = require base_path('bootstrap/app.php');
        $web->instance('request', Request::create('/'));
        $web->make(HttpKernel::class)->bootstrap();
        $registered = array_keys($web->make(ConsoleKernel::class)->all());
        $inConsole = $web->runningInConsole();
    } finally {
        $previous[0] === false ? putenv('APP_RUNNING_IN_CONSOLE') : putenv('APP_RUNNING_IN_CONSOLE='.$previous[0]);
        foreach (['_ENV' => $previous[1], '_SERVER' => $previous[2]] as $bag => $value) {
            if ($value === null) {
                unset($GLOBALS[$bag]['APP_RUNNING_IN_CONSOLE']);
            } else {
                $GLOBALS[$bag]['APP_RUNNING_IN_CONSOLE'] = $value;
            }
        }
    }

    expect($inConsole)->toBeFalse()
        ->and(array_diff(RunBackfill::ALLOWED, $registered))->toBe([]);
});
