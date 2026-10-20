<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Konventix\Compliance\Data\SubjectRequestsCardData;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Queries\SubjectRequestsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * `GET /admin/dashboard/compliance/subject-requests` (step-5 §6, R70): the
 * operator's open data-subject requests. Operator-wide — the operator is the
 * data controller — so the console's brand pick does not narrow it.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class SubjectRequestsCardController
{
    public function __invoke(ActionDispatcher $dispatcher): JsonResponse
    {
        $open = $dispatcher->query(SubjectRequestsQuery::class)
            ->whereIn('state', [DataSubjectRequestState::Received->value, DataSubjectRequestState::InProgress->value]);

        $today = CarbonImmutable::now()->startOfDay();
        $nearest = (clone $open)->min('deadline_at');

        return response()->json(new SubjectRequestsCardData(
            open: (clone $open)->count(),
            overdue: (clone $open)->where('deadline_at', '<', $today)->count(),
            nearestDeadline: $nearest === null ? null : CarbonImmutable::parse((string) $nearest)->toDateString(),
            url: route('admin.subject-requests.index', absolute: false),
        ));
    }
}
