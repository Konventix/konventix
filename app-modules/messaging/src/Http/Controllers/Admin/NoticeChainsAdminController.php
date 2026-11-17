<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Messaging\Actions\SaveNoticeChain;
use Konventix\Messaging\Data\ChainMemberData;
use Konventix\Messaging\Data\ChainRoleData;
use Konventix\Messaging\Data\ChainStageData;
use Konventix\Messaging\Data\ChainStageInputData;
use Konventix\Messaging\Data\DefaultChainStageData;
use Konventix\Messaging\Data\NoticeChainInputData;
use Konventix\Messaging\Data\NoticeGroupData;
use Konventix\Messaging\Data\NoticeTypeOptionData;
use Konventix\Messaging\Models\ChainStage;
use Konventix\Messaging\Notices\ChainLimits;
use Konventix\Messaging\Notices\ChainStages;
use Konventix\Messaging\Notices\ConfiguredChainStage;
use Konventix\Messaging\Notices\NoticeDelivery;
use Konventix\Messaging\Notices\NoticeGroups;
use Konventix\Messaging\Notices\NoticeType;
use Konventix\Messaging\Notices\NoticeTypeRegistry;
use Konventix\Messaging\Queries\NoticeChainSettingsQuery;
use Konventix\Messaging\Queries\NoticeGroupsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\BrandOptionData;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Permissions\RoleHolders;
use Konventix\Platform\Users\UserDirectory;

/**
 * Operator console: Notifications → Chains (#649 AP3, D-NTF-01..05). One
 * notice type at a time, picked at the top: its delivery mode, and who is
 * paged, in which order and after how long — Support's escalation page
 * (#464, #495), generalised, plus the brand filter (D-NTF-03) and the
 * on-call target (D-NTF-10). While a type has no chain the page shows its
 * default chain in words. Operator-level, `messaging.manage-notice-chains`
 * (operator-only). Authorization comes first on every action.
 *
 * The access warnings (D-ESC-09) ask the type's `NoticeSubject` who can see
 * its subjects on each brand and on the console, so a person or a role that
 * would be skipped is flagged before a notice ever fires.
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
final class NoticeChainsAdminController
{
    private const int SEARCH_MIN_CHARACTERS = 2;

    private const int SEARCH_LIMIT = 10;

    public function index(
        Request $request,
        OperatorContext $operators,
        ActionDispatcher $dispatcher,
        ConsoleScope $scope,
        UserDirectory $directory,
        ChainStages $stages,
        NoticeGroups $groupsLookup,
        NoticeTypeRegistry $types,
        RoleHolders $roleHolders,
    ): Response {
        $operatorId = $this->operatorId($operators);
        $rows = $dispatcher->query(NoticeChainSettingsQuery::class, $operatorId)->get();
        $type = $this->selectedType($request->query('type'), $types);

        $configured = $type === null ? [] : $stages->hydrate($rows->filter(fn (ChainStage $row): bool => $row->notice_type === $type->key)->values());
        $groups = $groupsLookup->describe($dispatcher->query(NoticeGroupsQuery::class, $operatorId)->get());
        $names = $directory->namesFor(array_values(array_unique(array_merge(
            [],
            ...array_map(fn (ConfiguredChainStage $stage): array => $stage->targets->userIds, $configured),
            ...array_column($groups, 'userIds'),
        ))));
        $places = $type === null ? [] : $this->places($operatorId, $type, $scope, $types);
        $brandNames = $stages->brandNamesOf($operatorId);
        $configuredTypes = $rows->pluck('notice_type')->unique()->all();

        return Inertia::render('admin/notifications/chains/Index', [
            'types' => array_values(array_map(fn (NoticeType $option): NoticeTypeOptionData => new NoticeTypeOptionData(
                key: $option->key,
                label: __($option->label),
                delivery: $stages->deliveryFor($operatorId, $option),
                configured: in_array($option->key, $configuredTypes, true),
            ), $types->all())),
            'type' => $type?->key,
            'delivery' => $type === null ? null : $stages->deliveryFor($operatorId, $type),
            'deliveries' => array_map(fn (NoticeDelivery $delivery): array => ['value' => $delivery->value, 'label' => $delivery->label()], NoticeDelivery::cases()),
            'stages' => array_map(fn (ConfiguredChainStage $stage): ChainStageData => new ChainStageData(
                position: $stage->position,
                delayMinutes: $stage->delayMinutes,
                pauseAtNight: $stage->pauseAtNight,
                members: array_map(fn (string $id): ChainMemberData => $this->member($id, $names, $places), $stage->targets->userIds),
                groupIds: $stage->targets->groupIds,
                roleKeys: $stage->targets->roleKeys,
                brandIds: $stage->brandIds,
                includesOnCall: $stage->targets->onCall,
            ), $configured),
            'defaultStages' => $type === null ? [] : array_map(
                fn (ConfiguredChainStage $stage): DefaultChainStageData => new DefaultChainStageData(
                    position: $stage->position,
                    delayMinutes: $stage->delayMinutes,
                    pauseAtNight: $stage->pauseAtNight,
                    targets: $this->describeTargets($stage),
                    brandOnly: $stage->requiresBrand,
                ),
                $stages->defaults($type),
            ),
            'roles' => $type === null ? [] : $this->roles($operatorId, $brandNames, $places, $roleHolders),
            'groups' => array_map(fn (array $group): NoticeGroupData => new NoticeGroupData(
                id: $group['id'],
                name: $group['name'],
                // map-ok: builds `ChainMemberData` objects; the guard's window sees the `=> [` of the next prop.
                members: array_map(fn (string $id): ChainMemberData => $this->member($id, $names, $places), $group['userIds']),
            ), $groups),
            'brands' => array_map(fn (string $id, string $name): array => (new BrandOptionData($id, $name))->toArray(), array_keys($brandNames), array_values($brandNames)),
            'limits' => [
                'firstMinDelay' => ChainLimits::FIRST_MIN_DELAY,
                'minDelay' => ChainLimits::MIN_DELAY,
                'maxDelay' => ChainLimits::MAX_DELAY,
                'maxStages' => ChainLimits::MAX_STAGES,
                'secondDefault' => ChainLimits::DEFAULT_SECOND_DELAY,
                'laterDefault' => ChainLimits::DEFAULT_LATER_DELAY,
            ],
        ]);
    }

    public function update(Request $request, string $type, OperatorContext $operators, ActionDispatcher $dispatcher): RedirectResponse
    {
        $operatorId = $this->operatorId($operators);

        // Validated after the capability: a Data parameter would validate
        // first and answer 422 to a caller who may not know the page exists.
        $dispatcher->query(NoticeChainSettingsQuery::class, $operatorId);

        $data = NoticeChainInputData::validateAndCreate($request->all());
        // map-ok: the stage inputs as the Action's argument pairs; the Action's input, not a response.
        $dispatcher->dispatch(SaveNoticeChain::class, $operatorId, $type, $data->delivery, array_map(fn (ChainStageInputData $stage): array => [
            'delayMinutes' => $stage->delayMinutes,
            'pauseAtNight' => $stage->pauseAtNight,
            'userIds' => $stage->userIds,
            'groupIds' => $stage->groupIds ?? [],
            'roleKeys' => $stage->roleKeys ?? [],
            'brandIds' => $stage->brandIds,
            'includesOnCall' => $stage->includesOnCall,
        ], $data->stages));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Notice chain saved.')]);

        return to_route('admin.notifications.chains.index', ['type' => $type]);
    }

    public function members(Request $request, OperatorContext $operators, ActionDispatcher $dispatcher, ConsoleScope $scope, UserDirectory $directory, NoticeTypeRegistry $types): JsonResponse
    {
        $operatorId = $this->operatorId($operators);

        // The search is part of the chains page.
        $dispatcher->query(NoticeChainSettingsQuery::class, $operatorId);

        // `?q[]=x` is a validation error, not a 500.
        $request->validate(['q' => ['nullable', 'string', 'max:100'], 'type' => ['nullable', 'string', 'max:100']]);

        $term = trim($request->string('q')->toString());

        if (mb_strlen($term) < self::SEARCH_MIN_CHARACTERS) {
            return response()->json(['users' => []]);
        }

        $type = $this->selectedType($request->query('type'), $types);
        $places = $type === null ? [] : $this->places($operatorId, $type, $scope, $types);

        // The access warning (D-ESC-09) at the moment of adding, not only on reload.
        return response()->json(['users' => array_map(
            fn (array $hit): array => [...$hit, 'lacksAccess' => $this->lacksAccess($hit['id'], $places)],
            $directory->search(mb_substr($term, 0, 100), null, self::SEARCH_LIMIT),
        )]);
    }

    private function selectedType(mixed $requested, NoticeTypeRegistry $types): ?NoticeType
    {
        if (is_string($requested) && $types->has($requested)) {
            return $types->get($requested);
        }

        $all = $types->all();

        return $all === [] ? null : reset($all);
    }

    /**
     * Where a person could be asked to see a notice of this type: the console
     * (a subject without a brand) and each brand of the scope. One question
     * per place, to the type's own `NoticeSubject`.
     *
     * @return list<array{brandId: string|null, label: string, viewers: list<string>}>
     */
    private function places(string $operatorId, NoticeType $type, ConsoleScope $scope, NoticeTypeRegistry $types): array
    {
        if ($types->subjectClassFor($type->subjectType) === null) {
            return [];
        }

        $subject = $types->subjectFor($type->subjectType);
        $places = [['brandId' => null, 'label' => __('Console'), 'viewers' => $subject->viewers($operatorId, null)]];

        foreach ($scope->brands() as $brand) {
            $places[] = ['brandId' => (string) $brand->getKey(), 'label' => $brand->name, 'viewers' => $subject->viewers($operatorId, (string) $brand->getKey())];
        }

        return $places;
    }

    /**
     * The roles a stage can name, each with its access warning (D-ESC-09):
     * where the operator's brands lack it, the brands where one of its
     * holders could not see the type's subjects, and the console when a
     * holder could not open a subject without a brand.
     *
     * @param  array<string, string>  $brandNames
     * @param  list<array{brandId: string|null, label: string, viewers: list<string>}>  $places
     * @return list<ChainRoleData>
     */
    private function roles(string $operatorId, array $brandNames, array $places, RoleHolders $roleHolders): array
    {
        ksort($brandNames);
        $brandIds = array_keys($brandNames);
        $available = $roleHolders->rolesForBrands($brandIds);
        $keys = array_column($available, 'key');
        $holdersByKey = $roleHolders->userIdsWithRoleKeys($brandIds, $keys);
        $viewersByBrand = [];
        $consoleViewers = [];

        foreach ($places as $place) {
            if ($place['brandId'] === null) {
                $consoleViewers = $place['viewers'];
            } else {
                $viewersByBrand[$place['brandId']] = $place['viewers'];
            }
        }

        $holdersByBrand = [];

        foreach ($brandIds as $brandId) {
            $holdersByBrand[$brandId] = $roleHolders->userIdsWithRoleKeys([$brandId], $keys);
        }

        return array_map(function (array $role) use ($brandNames, $holdersByKey, $holdersByBrand, $viewersByBrand, $consoleViewers, $places): ChainRoleData {
            $holders = $holdersByKey[$role['key']] ?? [];
            $lacks = [];

            if ($places !== [] && array_diff($holders, $consoleViewers) !== []) {
                $lacks[] = __('Console');
            }

            foreach ($role['brandIds'] as $brandId) {
                $onBrand = $holdersByBrand[$brandId][$role['key']] ?? [];

                if (isset($viewersByBrand[$brandId]) && array_diff($onBrand, $viewersByBrand[$brandId]) !== []) {
                    $lacks[] = $brandNames[$brandId];
                }
            }

            return new ChainRoleData(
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
     * @return list<string>
     */
    private function describeTargets(ConfiguredChainStage $stage): array
    {
        $targets = $stage->targets;
        $words = [];

        if ($targets->operatorAdmins) {
            $words[] = __('The console’s admins');
        }

        foreach ($targets->permissions as $permission) {
            $words[] = __('Holders of :permission on the brand', ['permission' => $permission]);
        }

        foreach ($targets->roleKeys as $roleKey) {
            $words[] = __('Role :role', ['role' => $roleKey]);
        }

        if ($targets->onCall) {
            $words[] = __('Whoever is on call');
        }

        return $words;
    }

    /**
     * @param  array<string, array{name: string, email: string, username?: string}>  $names
     * @param  list<array{brandId: string|null, label: string, viewers: list<string>}>  $places
     */
    private function member(string $id, array $names, array $places): ChainMemberData
    {
        return new ChainMemberData(
            id: $id,
            name: $names[$id]['name'] ?? null,
            email: $names[$id]['email'] ?? null,
            username: $names[$id]['username'] ?? null,
            lacksAccess: $this->lacksAccess($id, $places),
        );
    }

    /**
     * @param  list<array{brandId: string|null, label: string, viewers: list<string>}>  $places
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
