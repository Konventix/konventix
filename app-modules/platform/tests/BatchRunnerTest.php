<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\ExternalReferences\ExternalReferenceConflict;
use Konventix\Platform\Imports\BatchItemResult;
use Konventix\Platform\Imports\BatchRunner;
use Konventix\Platform\Imports\ImportContext;
use Konventix\Platform\Models\Brand;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('runs each item in its own transaction and reports per item', function (): void {
    $items = [['reference' => 'a', 'name' => 'A'], ['reference' => 'b', 'name' => ''], ['reference' => 'c', 'name' => 'C']];

    $results = app(BatchRunner::class)->run($items, function (array $item, int $index): BatchItemResult {
        if ($item['name'] === '') {
            throw ValidationException::withMessages(['name' => 'required']);
        }

        $brand = Brand::factory()->create(['name' => $item['name']]);

        return BatchItemResult::created($index, $brand->id, $item['reference']);
    });

    expect(array_map(fn (BatchItemResult $r) => $r->status, $results))->toBe(['created', 'failed', 'created'])
        ->and($results[1]->problem['code'])->toBe('validation_failed')
        ->and($results[1]->reference)->toBe('b')
        ->and(Brand::query()->whereIn('name', ['A', 'C'])->count())->toBe(2);
});

it('rolls a failing item back completely', function (): void {
    $results = app(BatchRunner::class)->run([['reference' => 'x']], function (): BatchItemResult {
        Brand::factory()->create(['name' => 'half-done']);

        throw new RuntimeException('late failure');
    });

    expect(Brand::query()->where('name', 'half-done')->exists())->toBeFalse()
        ->and($results[0]->problem['status'])->toBe(500)
        ->and($results[0]->problem['code'])->toBe('internal_error');
});

it('maps the expected exceptions to problems', function (): void {
    $throwables = [
        new AuthorizationException,
        new ModelNotFoundException,
        new ExternalReferenceConflict('taken'),
        new HttpException(409, 'busy'),
    ];

    $results = app(BatchRunner::class)->run(
        array_fill(0, count($throwables), ['reference' => 'r']),
        fn (array $item, int $index) => throw $throwables[$index],
    );

    expect(array_map(fn (BatchItemResult $r) => [$r->problem['status'], $r->problem['code']], $results))->toBe([
        [403, 'forbidden'],
        [404, 'not_found'],
        [409, 'external_reference_conflict'],
        [409, 'http_409'],
    ]);
});

it('reads the problem code of an HTTP exception that carries one', function (): void {
    $problem = new class(422, 'custom_code', 'nope') extends HttpException
    {
        public function __construct(int $status, public readonly string $problemCode, string $detail)
        {
            parent::__construct($status, $detail);
        }
    };

    $results = app(BatchRunner::class)->run([[]], fn () => throw $problem);

    expect($results[0]->problem)->toBe(['status' => 422, 'code' => 'custom_code', 'detail' => 'nope']);
});

it('refuses an empty batch and one above 500 items', function (): void {
    expect(fn () => app(BatchRunner::class)->run([], fn () => null))->toThrow(ValidationException::class)
        ->and(fn () => app(BatchRunner::class)->run(array_fill(0, 501, []), fn () => null))->toThrow(ValidationException::class);
});

it('answers 200 with the per-item data', function (): void {
    $response = app(BatchRunner::class)->respond([
        BatchItemResult::created(0, 'id-1', 'a'),
        BatchItemResult::failed(1, null, 422, 'validation_failed', 'bad'),
    ]);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))->toBe(['data' => [
            ['index' => 0, 'status' => 'created', 'id' => 'id-1', 'reference' => 'a'],
            ['index' => 1, 'status' => 'failed', 'problem' => ['status' => 422, 'code' => 'validation_failed', 'detail' => 'bad']],
        ]]);
});

it('covers an item\'s after-commit work with the import context and the frozen time', function (): void {
    $seen = [];
    $time = Carbon::parse('2024-03-02 10:00:00', 'UTC');

    app(BatchRunner::class)->run(
        [['at' => '2024-03-02T10:00:00Z'], ['at' => null]],
        function (array $item, int $index) use (&$seen): BatchItemResult {
            DB::afterCommit(function () use (&$seen, $index): void {
                $seen[$index] = [app(ImportContext::class)->active(), now()->toIso8601String()];
            });

            return BatchItemResult::created($index, 'id', null);
        },
        fn (array $item) => $item['at'] === null ? null : Carbon::parse($item['at']),
    );

    expect($seen[0])->toBe([true, $time->toIso8601String()])
        ->and($seen[1][0])->toBeTrue()
        ->and($seen[1][1])->not->toBe($time->toIso8601String())
        ->and(app(ImportContext::class)->active())->toBeFalse()
        ->and(Carbon::hasTestNow())->toBeFalse();
});

it('accepts string-keyed items and fails non-array ones without calling the handler', function (): void {
    $called = [];

    $results = app(BatchRunner::class)->run(
        ['first' => ['reference' => 'a'], 'second' => 'oops', 'third' => ['reference' => 'c']],
        function (array $item, int $index) use (&$called): BatchItemResult {
            $called[] = $index;

            return BatchItemResult::created($index, 'id', $item['reference']);
        },
    );

    expect(array_map(fn (BatchItemResult $r) => $r->status, $results))->toBe(['created', 'failed', 'created'])
        ->and($results[1]->problem['code'])->toBe('validation_failed')
        ->and($results[1]->reference)->toBeNull()
        ->and($called)->toBe([0, 2]);
});

it('masks the detail of a server-side HTTP exception unless debugging', function (): void {
    config(['app.debug' => false]);
    $results = app(BatchRunner::class)->run([[]], fn () => throw new HttpException(503, 'db host 10.0.0.5 down'));

    expect($results[0]->problem)->toBe(['status' => 503, 'code' => 'http_503', 'detail' => 'Something went wrong.']);
});
