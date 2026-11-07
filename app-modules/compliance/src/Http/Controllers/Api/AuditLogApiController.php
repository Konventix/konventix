<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Api;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Compliance\Data\ComplianceAuditEntryData;
use Konventix\Compliance\Http\Controllers\Api\Concerns\LocatesPolicies;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Compliance\Queries\AuditLogQuery;
use Konventix\Compliance\Support\OperatorBrandSlugs;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Users\UserDirectory;

/**
 * The audit trail through the token API (#740): the console's
 * (`Admin\AuditLogController`) over the same Query, newest first. Read-only
 * on purpose, as there: a trail a caller can edit answers no question.
 * `compliance.view-audit-log` is operator-only, so a brand-scoped token is
 * refused (403). Entries recorded on the operator host carry no brand and
 * stay listed (they cannot be told apart per operator); an entry of another
 * operator's brand does not.
 *
 * It is a personal-data read: it names people, and the call is itself
 * recorded (`extensibility.api.personal-data-read`).
 */
final class AuditLogApiController
{
    use LocatesPolicies;

    #[Endpoint(summary: 'List the audit trail, newest first', query: ['brand' => 'string', 'action' => 'string', 'search' => 'string', 'limit' => 'int', 'cursor' => 'string'])]
    #[Returns(list: true, data: ComplianceAuditEntryData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope, UserDirectory $users): JsonResponse
    {
        // The capability first (403 and its audit), then the operator-level rule.
        $dispatcher->query(AuditLogQuery::class);
        $this->requireOperatorLevel();

        $brand = $request->query('brand');
        $brandId = is_string($brand) && $brand !== '' ? $this->brandId($brand) : null;
        $action = $request->query('action');
        $search = $request->query('search');
        $search = is_string($search) && trim($search) !== '' ? trim($search) : null;
        $personIds = $search === null ? [] : array_column($users->search($search, $scope->brandIds(), 50), 'id');

        $page = $dispatcher->query(AuditLogQuery::class, $brandId, $search, $personIds, is_string($action) && $action !== '' ? $action : null)
            ->where(fn (Builder $inner) => $inner->whereNull('brand_id')->orWhereIn('brand_id', $scope->brandIds()))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));
        $slugs = app(OperatorBrandSlugs::class);

        return ListEnvelope::from($page, fn (AuditLogEntry $entry): array => ComplianceAuditEntryData::ofModel($entry, $slugs->slugOf($entry->brand_id))->toArray());
    }
}
