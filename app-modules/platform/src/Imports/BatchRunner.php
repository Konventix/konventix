<?php

declare(strict_types=1);

namespace Konventix\Platform\Imports;

use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\DryRun\DryRunContext;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\ExternalReferences\ExternalReferenceConflict;
use Konventix\Platform\Models\Brand;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Per-item transactions for import batches (spec §4.6): one bad row never
 * takes the good ones with it, and a rerun is safe through the references.
 */
final class BatchRunner
{
    public const int MAX_ITEMS = 500;

    /**
     * Import context (and, when `$occurredAt` answers a time, the import
     * clock) wrap each item's transaction, so the item's after-commit work
     * still runs inside them.
     *
     * @param  array<int|string, mixed>  $items  a JSON object arrives string-keyed, and an item may not be an object
     * @param  callable(array<string, mixed>, int): BatchItemResult  $handle
     * @param  (callable(array<string, mixed>): ?CarbonInterface)|null  $occurredAt
     * @return list<BatchItemResult>
     */
    public function run(array $items, callable $handle, ?callable $occurredAt = null): array
    {
        if ($items === [] || count($items) > self::MAX_ITEMS) {
            throw ValidationException::withMessages(['items' => 'Send between 1 and '.self::MAX_ITEMS.' items.']);
        }

        $results = [];

        foreach (array_values($items) as $index => $item) {
            if (! is_array($item)) {
                $results[] = BatchItemResult::failed($index, null, 422, 'validation_failed', 'Each item must be an object.');

                continue;
            }

            try {
                $time = $occurredAt === null ? null : $occurredAt($item);
                $transaction = fn (): BatchItemResult => DB::transaction(fn () => $handle($item, $index));

                $results[] = app(ImportContext::class)->run(
                    fn (): BatchItemResult => $time === null ? $transaction() : ImportClock::at($time, $transaction),
                );
            } catch (Throwable $e) {
                report_if(! $this->isExpected($e), $e);
                $results[] = $this->failure($index, $item, $e);
            }
        }

        $this->audit($results);

        return $results;
    }

    /**
     * One audit entry per batch (D-V1-14, #744), for every import kind: who
     * (the ambient actor, a token when it is one), what kind, from which
     * source, for which brand, and how many items were created, already
     * existed or failed. Counts and names only, never an item (accounts and
     * orders carry personal data). The kind is the import route's own name
     * (`api.v1.imports.orders.store` records `orders`), so a new import is
     * covered the day it uses the runner. A dry run records nothing: its
     * rows roll back and nothing happened.
     *
     * @param  list<BatchItemResult>  $results
     */
    private function audit(array $results): void
    {
        if (app(DryRunContext::class)->active()) {
            return;
        }

        $request = request();
        $brand = $request->attributes->get('brand');
        $brandId = $brand instanceof Brand ? (string) $brand->getKey() : null;
        $route = (string) $request->route()?->getName();
        $kind = $route === '' ? 'unknown' : (preg_replace(['/^api\.v1\.(imports\.)?/', '/\.store$/'], '', $route) ?? $route);
        $count = fn (string $status): int => count(array_filter($results, fn (BatchItemResult $r): bool => $r->status === $status));

        AfterCommit::dispatch(new PlatformActionRecorded('platform.import-batch', $brandId ?? $kind, $brandId, [
            'kind' => $kind,
            'source' => $request->query('source') === null ? null : mb_substr((string) $request->query('source'), 0, 100),
            'created' => $count('created'),
            'existing' => $count('existing'),
            'failed' => $count('failed'),
        ]));
    }

    /**
     * @param  list<BatchItemResult>  $results
     */
    public function respond(array $results): JsonResponse
    {
        return response()->json(['data' => array_map(fn (BatchItemResult $r) => $r->toArray(), $results)]);
    }

    private function isExpected(Throwable $e): bool
    {
        return $e instanceof ValidationException || $e instanceof AuthorizationException
            || $e instanceof ModelNotFoundException
            || $e instanceof ExternalReferenceConflict || $e instanceof HttpExceptionInterface;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function failure(int $index, array $item, Throwable $e): BatchItemResult
    {
        $reference = isset($item['reference']) ? (string) $item['reference'] : null;

        return match (true) {
            $e instanceof ValidationException => BatchItemResult::failed($index, $reference, 422, 'validation_failed', collect($e->errors())->flatten()->implode(' ')),
            $e instanceof AuthorizationException => BatchItemResult::failed($index, $reference, 403, 'forbidden', 'Not allowed.'),
            $e instanceof ModelNotFoundException => BatchItemResult::failed($index, $reference, 404, 'not_found', 'A referenced entity does not exist.'),
            $e instanceof ExternalReferenceConflict => BatchItemResult::failed($index, $reference, 409, 'external_reference_conflict', $e->getMessage()),
            $e instanceof HttpExceptionInterface => BatchItemResult::failed($index, $reference, $e->getStatusCode(), $this->problemCodeOf($e), $e->getStatusCode() >= 500 && ! config('app.debug') ? 'Something went wrong.' : $e->getMessage()),
            default => BatchItemResult::failed($index, $reference, 500, 'internal_error', config('app.debug') ? $e->getMessage() : 'Something went wrong.'),
        };
    }

    /**
     * Platform may not import Extensibility's ApiProblem, so its machine code
     * is read by property name; any other HTTP exception gets `http_<status>`.
     */
    private function problemCodeOf(HttpExceptionInterface $e): string
    {
        $code = property_exists($e, 'problemCode') ? $e->problemCode : null;

        return is_string($code) ? $code : 'http_'.$e->getStatusCode();
    }
}
