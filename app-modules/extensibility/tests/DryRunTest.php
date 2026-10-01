<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Imports\BatchItemResult;
use Konventix\Platform\Imports\BatchRunner;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\ExternalReference;

it('rolls a dry run back and says so', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    Route::middleware('api-v1')->prefix('v1')->post('probe-dry', function () {
        Brand::factory()->create(['name' => 'dry']);

        return response()->json(['ok' => true], 201);
    })->defaults('dryRunSafe', true);

    $this->postJson(apiUrl('probe-dry?dryRun=true'), [], apiHeaders($secret))
        ->assertStatus(201)->assertHeader('Konventix-Dry-Run', 'true');

    expect(Brand::query()->where('name', 'dry')->exists())->toBeFalse();
});

it('keeps the rows of a request that is not a dry run', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    Route::middleware('api-v1')->prefix('v1')->post('probe-wet-write', function () {
        Brand::factory()->create(['name' => 'kept']);

        return response()->json(['ok' => true], 201);
    })->defaults('dryRunSafe', true);

    $this->postJson(apiUrl('probe-wet-write'), [], apiHeaders($secret))
        ->assertStatus(201)->assertHeaderMissing('Konventix-Dry-Run');

    expect(Brand::query()->where('name', 'kept')->exists())->toBeTrue();
});

it('refuses a dry run where the route does not support one', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    Route::middleware('api-v1')->prefix('v1')->post('probe-wet', fn () => response()->json([], 201));

    $this->postJson(apiUrl('probe-wet?dryRun=true'), [], apiHeaders($secret))
        ->assertStatus(400)->assertJsonPath('code', 'dry_run_unsupported');
});

it('leaves no rows and no external references after a dry-run batch', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    Route::middleware('api-v1')->prefix('v1')->post('probe-batch', function () {
        $runner = app(BatchRunner::class);

        return $runner->respond($runner->run([['reference' => 'ref-1']], function (array $item, int $index): BatchItemResult {
            $claim = app(ExternalReferences::class)->claim('dry-source', 'brand', $item['reference'], null, fn () => Brand::factory()->create(['name' => 'batch-dry'])->id);

            return BatchItemResult::created($index, $claim->id, $item['reference']);
        }));
    })->defaults('dryRunSafe', true);

    $this->postJson(apiUrl('probe-batch?dryRun=true'), [], apiHeaders($secret))
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')
        ->assertJsonPath('data.0.status', 'created');

    expect(Brand::query()->where('name', 'batch-dry')->exists())->toBeFalse()
        ->and(ExternalReference::query()->where('source', 'dry-source')->exists())->toBeFalse();
});

it('does not let a dry run answer the real run with the same idempotency key', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    Route::middleware('api-v1')->prefix('v1')->post('probe-idem', function () {
        Brand::factory()->create(['name' => 'idem-real']);

        return response()->json(['ok' => true], 201);
    })->defaults('dryRunSafe', true);
    $headers = [...apiHeaders($secret), 'Idempotency-Key' => 'dry-then-real'];

    $this->postJson(apiUrl('probe-idem?dryRun=true'), [], $headers)->assertStatus(201);
    $this->postJson(apiUrl('probe-idem'), [], $headers)->assertStatus(201)->assertHeaderMissing('Idempotent-Replayed');

    expect(Brand::query()->where('name', 'idem-real')->exists())->toBeTrue();
});

it('marks an error answer of a dry run too', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    Route::middleware('api-v1')->prefix('v1')->post('probe-dry-fail', fn () => abort(409, 'no'))->defaults('dryRunSafe', true);

    $this->postJson(apiUrl('probe-dry-fail?dryRun=true'), [], apiHeaders($secret))
        ->assertStatus(409)->assertHeader('Konventix-Dry-Run', 'true');
});
