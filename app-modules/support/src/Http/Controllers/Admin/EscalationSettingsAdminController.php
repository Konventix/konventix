<?php

declare(strict_types=1);

namespace Konventix\Support\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Permissions\RoleHolders;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Support\Actions\SaveEscalationStages;
use Konventix\Support\Data\EscalationGroupData;
use Konventix\Support\Data\EscalationMemberData;
use Konventix\Support\Data\EscalationRoleData;
use Konventix\Support\Data\EscalationStageData;
use Konventix\Support\Data\EscalationStageInputData;
use Konventix\Support\Data\EscalationStagesInputData;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Escalation\ConfiguredEscalationStage;
use Konventix\Support\Escalation\EscalationStage;
use Konventix\Support\Lookups\EscalationGroups;
use Konventix\Support\Lookups\EscalationStages;
use Konventix\Support\Lookups\RequestViewers;
use Konventix\Support\Queries\EscalationGroupsQuery;
use Konventix\Support\Queries\EscalationSettingsQuery;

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

    public function index(OperatorContext $operators, ActionDispatcher $dispatcher, ConsoleScope $scope, UserDirectory $directory, EscalationStages $stages, EscalationGroups $groupsLookup, RequestViewers $viewers, RoleHolders $roleHolders): Response
    {
        $operatorId = $this->operatorId($operators);

        $configured = $stages->hydrate($dispatcher->query(EscalationSettingsQuery::class, $operatorId)->get());
        $groups = $groupsLookup->describe($dispatcher->query(EscalationGroupsQuery::class, $operatorId)->get());
        $names = $directory->namesFor(array_values(array_unique(array_merge(
            [],
            ...array_map(fn (ConfiguredEscalationStage $stage): array => $stage->targets->userIds, $configured),
            ...array_column($groups, 'userIds'),
        ))));

        $places = $this->places($scope, $viewers);

        return Inertia::render('admin/support-escalation/Index', [
            'stages' => array_map(fn (ConfiguredEscalationStage $stage): EscalationStageData => new EscalationStageData(
                position: $stage->position,
                delayMinutes: $stage->delayMinutes,
                pauseAtNight: $stage->pauseAtNight,
                members: array_map(fn (string $id): EscalationMemberData => $this->member($id, $names, $places), $stage->targets->userIds),
                groupIds: $stage->targets->groupIds,
                roleKeys: $stage->targets->roleKeys,
            ), $configured),
            'roles' => $this->roles($operatorId, $stages, $viewers, $roleHolders),
            'groups' => array_map(fn (array $group): EscalationGroupData => new EscalationGroupData(
                id: $group['id'],
                name: $group['name'],
                members: array_map(fn (string $id): EscalationMemberData => $this->member($id, $names, $places), $group['userIds']),
            ), $groups),
            'limits' => [
                'firstMinDelay' => EscalationStage::FIRST_MIN_DELAY,
                'minDelay' => EscalationStage::MIN_DELAY,
                'maxDelay' => EscalationStage::MAX_DELAY,
                'maxStages' => SaveEscalationStages::MAX_STAGES,
                'secondDefault' => EscalationStage::DEFAULT_SECOND_DELAY,
                'laterDefault' => EscalationStage::DEFAULT_LATER_DELAY,
            ],
        ]);
    }

    public function update(Request $request, OperatorContext $operators, ActionDispatcher $dispatcher): RedirectResponse
    {
        $operatorId = $this->operatorId($operators);

        // Validated after the capability: a Data parameter would validate
        // first and answer 422 to a caller who may not know the page exists.
        $dispatcher->query(EscalationSettingsQuery::class, $operatorId);

        $data = EscalationStagesInputData::validateAndCreate($request->all());
        $dispatcher->dispatch(SaveEscalationStages::class, $operatorId, array_map(fn (EscalationStageInputData $stage): array => [
            'delayMinutes' => $stage->delayMinutes,
            'pauseAtNight' => $stage->pauseAtNight,
            'userIds' => $stage->userIds,
            'groupIds' => $stage->groupIds ?? [],
            'roleKeys' => $stage->roleKeys ?? [],
        ], $data->stages));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Escalation saved.')]);

        return to_route('admin.support.escalation.index');
    }

    public function members(Request $request, OperatorContext $operators, ActionDispatcher $dispatcher, ConsoleScope $scope, UserDirectory $directory, RequestViewers $viewers): JsonResponse
    {
        // The search is part of the settings page.
        $dispatcher->query(EscalationSettingsQuery::class, $this->operatorId($operators));

        // `?q[]=x` is a validation error, not a 500.
        $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        $term = trim($request->string('q')->toString());

        if (mb_strlen($term) < self::SEARCH_MIN_CHARACTERS) {
            return response()->json(['users' => []]);
        }

        $places = $this->places($scope, $viewers);

        // The access warning (D-ESC-09) at the moment of adding, not only on reload.
        return response()->json(['users' => array_map(
            fn (array $hit): array => [...$hit, 'lacksAccess' => $this->lacksAccess($hit['id'], $places)],
            $directory->search(mb_substr($term, 0, 100), null, self::SEARCH_LIMIT),
        )]);
    }

    /**
     * The roles a stage can name, each with its access warning (D-ESC-09):
     * where the operator's brands lack it, where it does not grant viewing
     * requests, and the console when a current holder cannot open console
     * filings. Brand ids go in sorted, so labels do not flip between loads.
     *
     * @return list<EscalationRoleData>
     */
    private function roles(string $operatorId, EscalationStages $stages, RequestViewers $viewers, RoleHolders $roleHolders): array
    {
        // The brand set the save validates role keys against, not the scope's.
        $brandNames = $stages->brandNamesOf($operatorId);

        ksort($brandNames);
        $consoleViewers = $viewers->forBrand(null);
        $available = $roleHolders->rolesForBrands(array_keys($brandNames));
        $holdersByKey = $roleHolders->userIdsWithRoleKeys(array_keys($brandNames), array_column($available, 'key'));

        return array_map(function (array $role) use ($roleHolders, $brandNames, $consoleViewers, $holdersByKey): EscalationRoleData {
            $granting = $roleHolders->brandIdsWhereRoleGrants($role['key'], $role['brandIds'], Permission::ViewRequests->value);
            $holders = $holdersByKey[$role['key']] ?? [];
            $lacks = array_values(array_map(fn (string $id): string => $brandNames[$id], array_diff($role['brandIds'], $granting)));

            if (array_diff($holders, $consoleViewers) !== []) {
                array_unshift($lacks, __('Console'));
            }

            return new EscalationRoleData(
                key: $role['key'],
                label: $role['label'],
                presentOn: array_map(fn (string $id): string => $brandNames[$id], $role['brandIds']),
                missingOn: array_values(array_diff_key($brandNames, array_flip($role['brandIds']))),
                lacksAccess: $lacks,
                holderCount: count($holders),
            );
        }, $available);
    }

    /**
     * @param  array<string, array{name: string, email: string}>  $names
     * @param  list<array{label: string, viewers: list<string>}>  $places
     */
    private function member(string $id, array $names, array $places): EscalationMemberData
    {
        return new EscalationMemberData(
            id: $id,
            name: $names[$id]['name'] ?? null,
            email: $names[$id]['email'] ?? null,
            lacksAccess: $this->lacksAccess($id, $places),
        );
    }

    /**
     * One query per place: who can open its requests. The console counts as a place too.
     *
     * @return list<array{label: string, viewers: list<string>}>
     */
    private function places(ConsoleScope $scope, RequestViewers $viewers): array
    {
        $places = [['label' => __('Console'), 'viewers' => $viewers->forBrand(null)]];

        foreach ($scope->brands() as $brand) {
            $places[] = ['label' => $brand->name, 'viewers' => $viewers->forBrand((string) $brand->getKey())];
        }

        return $places;
    }

    /**
     * @param  list<array{label: string, viewers: list<string>}>  $places
     * @return list<string>
     */
    private function lacksAccess(string $userId, array $places): array
    {
        return array_values(array_map(
            fn (array $place): string => $place['label'],
            array_filter($places, fn (array $place): bool => ! in_array($userId, $place['viewers'], true)),
        ));
    }

    private function operatorId(OperatorContext $operators): string
    {
        return $operators->id() ?? abort(404);
    }
}
