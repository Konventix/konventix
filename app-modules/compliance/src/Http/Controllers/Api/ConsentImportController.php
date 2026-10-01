<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Compliance\Actions\Imports\GrantImportedConsents;
use Konventix\Compliance\Actions\Imports\ImportConsents;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Queries\ConsentCountsQuery;
use Konventix\Compliance\Support\OutstandingConsentCounts;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Imports\BatchRunner;
use Konventix\Platform\Models\Scopes\BrandScope;

final class ConsentImportController
{
    #[Endpoint(summary: 'Import consents given elsewhere, one result per item', errors: ['validation_failed', 'http_422'], requestShape: ['items' => 'object[]'], query: ['source' => 'string!'])]
    #[Returns(batch: true)]
    public function store(Request $request, BatchRunner $batches, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        $source = $this->source($request);

        // No `$occurredAt` resolver on purpose: the ImportClock would freeze now()
        // at `grantedAt`, and "the published version in effect" (`current`) must be
        // judged at the real time of the import. `grantedAt` dates the consent row
        // itself; `created_at` honestly says when the row was written.
        return $batches->respond($batches->run(
            (array) $request->input('items', []),
            fn (array $item, int $index) => $dispatcher->dispatch(ImportConsents::class, $brand, $source, $item, $index),
        ));
    }

    /**
     * The #350 command's logic: the brand's required versions to every member
     * who holds none yet. `source` (optional) names the capture context.
     */
    #[Endpoint(summary: 'Grant the required policy versions to every member who holds none', errors: ['validation_failed'], requestShape: ['grantedAt' => 'datetime', 'joinedBy' => '?datetime', 'dryRun' => '?bool'], query: ['source' => 'string'])]
    #[Returns(shape: ['members' => 'int', 'granted' => 'int', 'skipped' => 'int'])]
    public function grantImported(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $data = $request->validate([
            'grantedAt' => ['required', 'date', 'before_or_equal:now'],
            'joinedBy' => ['nullable', 'date', 'before_or_equal:now'],
            'dryRun' => ['nullable', 'boolean'],
        ]);

        $grantedAt = CarbonImmutable::parse($data['grantedAt'])->utc();
        $joinedBy = isset($data['joinedBy']) ? CarbonImmutable::parse($data['joinedBy'])->utc() : $grantedAt;

        $result = $dispatcher->dispatch(
            GrantImportedConsents::class, $request->attributes->get('brand'), $grantedAt, $joinedBy,
            (bool) ($data['dryRun'] ?? false), (string) ($request->query('source') ?: 'eventula-import'),
        );

        return response()->json(['data' => [
            'members' => $result['members'],
            'granted' => $result['granted'],
            'skipped' => $result['skipped'],
        ]]);
    }

    #[Endpoint(summary: 'Count consents by policy version and capture context', errors: ['http_422'], query: ['source' => 'string'])]
    #[Returns(shape: [['policy' => 'string', 'version' => 'string', 'captureContext' => '?string', 'count' => 'int']], extra: ['outstanding' => 'object[]'])]
    public function summary(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        $counts = $dispatcher->query(ConsentCountsQuery::class)->get();
        $versions = PolicyVersion::withoutBrandScope()
            ->with(['policy' => fn ($q) => $q->withoutGlobalScope(BrandScope::class)])
            ->whereIn('id', $counts->pluck('policy_version_id')->unique()->all())
            ->get()->keyBy('id');

        return response()->json([
            'data' => $counts->map(fn (Consent $row): array => [
                'policy' => $versions[$row->policy_version_id]->policy->slug,
                'version' => $versions[$row->policy_version_id]->version,
                'captureContext' => $row->capture_context,
                'count' => (int) $row->getAttribute('total'),
            ])->values()->all(),
            'outstanding' => array_values(array_filter(
                app(OutstandingConsentCounts::class)->for($brand),
                fn (array $row): bool => $row['count'] > 0,
            )),
        ]);
    }

    private function source(Request $request): string
    {
        $source = (string) $request->query('source', '');
        abort_if($source === '', 422, 'source is required');

        return $source;
    }
}
