<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Platform\Imports\ImportContext;

it('activates the import context for an api-import request and not for the next one', function (): void {
    Route::middleware('api-import')->get('probe-import', fn () => response()->json(['active' => app(ImportContext::class)->active()]));
    Route::get('probe-plain', fn () => response()->json(['active' => app(ImportContext::class)->active()]));

    $this->getJson('/probe-import')->assertOk()->assertJsonPath('active', true);

    // Octane flushes scoped instances between requests; the test kernel does not.
    app()->forgetScopedInstances();

    $this->getJson('/probe-plain')->assertOk()->assertJsonPath('active', false);
});
