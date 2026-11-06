<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Api;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Konventix\Compliance\Actions\RefuseSubjectRequest;
use Konventix\Compliance\Data\ComplianceSubjectRequestData;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Http\Controllers\Api\Concerns\LocatesPolicies;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Compliance\Models\DataSubjectRequestResponse;
use Konventix\Compliance\Queries\SubjectRequestsQuery;
use Konventix\Compliance\Support\OperatorBrandSlugs;
use Konventix\Compliance\Support\SubjectRequestConsoleReader;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Users\UserDirectory;

/**
 * The data subject request queue through the token API (#740): the console's
 * list and detail (`Admin\SubjectRequestController`) over the same Query. The
 * capabilities are operator-only, so a brand-scoped token is refused (403);
 * beyond that a token reaches only the requests filed on its operator's
 * brands, another operator's are 404. Reads only: nothing here starts an
 * export or an erasure, and nothing returns the archive.
 */
final class SubjectRequestApiController
{
    use LocatesPolicies;

    #[Endpoint(summary: 'List the data subject requests, by deadline', query: ['brand' => 'string', 'state' => 'string', 'type' => 'string', 'search' => 'string', 'limit' => 'int', 'cursor' => 'string'])]
    #[Returns(list: true, data: ComplianceSubjectRequestData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope, UserDirectory $users, SubjectRequestConsoleReader $reader): JsonResponse
    {
        // The capability first (403 and its audit), then the operator-level rule.
        $dispatcher->query(SubjectRequestsQuery::class);
        $this->requireOperatorLevel();

        $brand = $request->query('brand');
        $brandId = is_string($brand) && $brand !== '' ? $this->brandId($brand) : null;
        $state = $this->filter($request, 'state', array_column(DataSubjectRequestState::cases(), 'value'));
        $type = $this->filter($request, 'type', array_column(DataSubjectRequestType::cases(), 'value'));
        $search = $request->query('search');
        $search = is_string($search) && trim($search) !== '' ? trim($search) : null;
        $reach = $scope->brandIds();
        $personIds = $search === null ? [] : array_column($users->search($search, $reach, 50), 'id');

        $page = $this->inScope($dispatcher->query(SubjectRequestsQuery::class, $brandId, $state, $type, $search, $personIds))
            ->orderBy('deadline_at')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        $items = $page->items();
        $people = $users->namesFor(array_values(array_unique(array_filter(array_map(fn (DataSubjectRequest $r): ?string => $r->subject_id, $items)))), $reach);
        $pending = $reader->openModuleCounts(array_values(array_map(fn (DataSubjectRequest $r): string => (string) $r->getKey(), $items)));
        $slugs = app(OperatorBrandSlugs::class);

        return ListEnvelope::from($page, fn (DataSubjectRequest $r): array => ComplianceSubjectRequestData::ofModel(
            $r, $slugs->slugOf($r->filed_on_brand_id), $people[$r->subject_id ?? ''] ?? null, (int) ($pending[$r->getKey()] ?? 0),
        )->toArray());
    }

    #[Endpoint(summary: 'Show a data subject request with its per-module responses')]
    #[Returns(data: ComplianceSubjectRequestData::class)]
    public function show(string $subjectRequest, ActionDispatcher $dispatcher, ConsoleScope $scope, UserDirectory $users, GdprHandlerRegistry $registry): JsonResponse
    {
        $dispatcher->query(SubjectRequestsQuery::class);
        $this->requireOperatorLevel();

        /** @var DataSubjectRequest $model */
        $model = $this->inScope($dispatcher->query(SubjectRequestsQuery::class))->whereKey($subjectRequest)->firstOrFail();
        $person = $model->subject_id === null ? null : ($users->namesFor([$model->subject_id], $scope->brandIds())[$model->subject_id] ?? null);

        $responses = $model->responses()->orderBy('module')->get();
        // A withdrawal never fanned out (ADR-0050 §8): nothing is owed, so nothing is missing.
        $missing = $model->type === DataSubjectRequestType::ConsentWithdrawal
            ? []
            : array_values(array_diff($registry->moduleNames(), $responses->pluck('module')->all()));

        return response()->json(['data' => ComplianceSubjectRequestData::ofModel(
            $model,
            app(OperatorBrandSlugs::class)->slugOf($model->filed_on_brand_id),
            $person,
            null,
            array_values(array_map(fn (DataSubjectRequestResponse $r): array => [
                'module' => $r->module,
                'state' => $r->state->value,
                'respondedAt' => $r->responded_at?->toIso8601String(),
            ], $responses->all())),
            $missing,
        )->toArray()]);
    }

    /**
     * Refuses a request on a stated legal ground (Art. 12(5), 17(3) GDPR): the
     * requester is told by mail, so it is never a dry run, and it is API-only
     * (no MCP tool). The audit entry (`SubjectRequestRefused`) names the
     * token. A fulfilled request cannot be refused afterwards: 409.
     */
    #[Endpoint(summary: 'Refuse a data subject request on a stated ground', errors: ['validation_failed', 'http_409'], requestShape: ['reasonCode' => 'string'])]
    #[Returns(data: ComplianceSubjectRequestData::class)]
    public function refuse(Request $request, string $subjectRequest, ActionDispatcher $dispatcher, ConsoleScope $scope, UserDirectory $users): JsonResponse
    {
        $dispatcher->query(SubjectRequestsQuery::class);
        $this->requireOperatorLevel();

        /** @var DataSubjectRequest $model */
        $model = $this->inScope($dispatcher->query(SubjectRequestsQuery::class))->whereKey($subjectRequest)->firstOrFail();

        // The capability before the body: a token without it gets 403, not a 422.
        $dispatcher->assertAllowed(RefuseSubjectRequest::class, $model);
        $validated = $request->validate(['reasonCode' => ['required', 'string', 'max:100']]);

        try {
            $refused = $dispatcher->dispatch(RefuseSubjectRequest::class, $model, $validated['reasonCode']);
        } catch (InvalidArgumentException $e) {
            abort(409, $e->getMessage());
        }

        $person = $refused->subject_id === null ? null : ($users->namesFor([$refused->subject_id], $scope->brandIds())[$refused->subject_id] ?? null);

        return response()->json(['data' => ComplianceSubjectRequestData::ofModel($refused, app(OperatorBrandSlugs::class)->slugOf($refused->filed_on_brand_id), $person)->toArray()]);
    }

    /**
     * Only the requests filed on a brand of the token's operator.
     *
     * @param  Builder<DataSubjectRequest>  $query
     * @return Builder<DataSubjectRequest>
     */
    private function inScope(Builder $query): Builder
    {
        return $query->whereIn('filed_on_brand_id', app(ConsoleScope::class)->brandIds());
    }

    /** @param  list<string>  $allowed */
    private function filter(Request $request, string $key, array $allowed): ?string
    {
        $value = $request->query($key);

        return is_string($value) && in_array($value, $allowed, true) ? $value : null;
    }
}
