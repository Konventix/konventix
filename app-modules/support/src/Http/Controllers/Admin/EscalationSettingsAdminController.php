<?php

declare(strict_types=1);

namespace Konventix\Support\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Support\Actions\SaveEscalationStages;
use Konventix\Support\Data\EscalationMemberData;
use Konventix\Support\Data\EscalationStageData;
use Konventix\Support\Data\EscalationStageInputData;
use Konventix\Support\Data\EscalationStagesInputData;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Escalation\EscalationStage;
use Konventix\Support\Queries\EscalationStages;
use Konventix\Support\Queries\RequestViewers;

/**
 * Operator console: who is paged for a Support request, in which order and
 * after how long (#464). Operator-level, `support.manage-escalation`
 * (operator-only). Authorization comes first on every action.
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
final class EscalationSettingsAdminController
{
    private const int SEARCH_MIN_CHARACTERS = 2;

    private const int SEARCH_LIMIT = 10;

    public function index(OperatorContext $operators, ConsoleScope $scope, UserDirectory $directory, EscalationStages $stages, RequestViewers $viewers): Response
    {
        Gate::authorize(Permission::ManageEscalation->value);

        $configured = $stages->configured($this->operatorId($operators));
        $names = $directory->namesFor(array_values(array_unique(array_merge([], ...array_map(
            fn (EscalationStage $stage): array => $stage->userIds,
            $configured,
        )))));

        // One query per place: who can open its requests; the console counts as a place too.
        $places = [['label' => __('Console'), 'viewers' => $viewers->forBrand(null)]];

        foreach ($scope->brands() as $brand) {
            $places[] = ['label' => $brand->name, 'viewers' => $viewers->forBrand((string) $brand->getKey())];
        }

        return Inertia::render('admin/support-escalation/Index', [
            'stages' => array_map(fn (EscalationStage $stage): EscalationStageData => new EscalationStageData(
                position: $stage->position,
                delayMinutes: $stage->delayMinutes,
                pauseAtNight: $stage->pauseAtNight,
                members: array_map(fn (string $id): EscalationMemberData => new EscalationMemberData(
                    id: $id,
                    name: $names[$id]['name'] ?? null,
                    email: $names[$id]['email'] ?? null,
                    lacksAccess: array_values(array_map(
                        fn (array $place): string => $place['label'],
                        array_filter($places, fn (array $place): bool => ! in_array($id, $place['viewers'], true)),
                    )),
                ), $stage->userIds),
            ), $configured),
            'limits' => [
                'minDelay' => EscalationStage::MIN_DELAY,
                'maxDelay' => EscalationStage::MAX_DELAY,
                'maxStages' => SaveEscalationStages::MAX_STAGES,
                'secondDefault' => EscalationStage::DEFAULT_SECOND_DELAY,
                'laterDefault' => EscalationStage::DEFAULT_LATER_DELAY,
            ],
        ]);
    }

    public function update(Request $request, OperatorContext $operators, SaveEscalationStages $save, AuditRecorder $audit): RedirectResponse
    {
        Gate::authorize(Permission::ManageEscalation->value);

        // Validated after the gate: a Data parameter would validate first and
        // answer 422 to a caller who may not know the page exists.
        $data = EscalationStagesInputData::validateAndCreate($request->all());
        $operatorId = $this->operatorId($operators);

        $save->handle($operatorId, array_map(fn (EscalationStageInputData $stage): array => [
            'delayMinutes' => $stage->delayMinutes,
            'pauseAtNight' => $stage->pauseAtNight,
            'userIds' => $stage->userIds,
        ], $data->stages));

        $audit->record(
            action: 'support.escalation.saved',
            subjectId: $operatorId,
            context: [
                'stages' => count($data->stages),
                'layout' => implode(' | ', array_map(
                    fn (EscalationStageInputData $stage): string => $stage->delayMinutes.'m x'.count($stage->userIds),
                    $data->stages,
                )),
            ],
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Escalation saved.')]);

        return to_route('admin.support.escalation.index');
    }

    public function members(Request $request, UserDirectory $directory): JsonResponse
    {
        Gate::authorize(Permission::ManageEscalation->value);

        // `?q[]=x` is a validation error, not a 500.
        $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        $term = trim($request->string('q')->toString());

        if (mb_strlen($term) < self::SEARCH_MIN_CHARACTERS) {
            return response()->json(['users' => []]);
        }

        return response()->json(['users' => $directory->search(mb_substr($term, 0, 100), null, self::SEARCH_LIMIT)]);
    }

    private function operatorId(OperatorContext $operators): string
    {
        return $operators->id() ?? abort(404);
    }
}
