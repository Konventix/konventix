<?php

declare(strict_types=1);

namespace Konventix\Support\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Support\Actions\CreateEscalationGroup;
use Konventix\Support\Actions\DeleteEscalationGroup;
use Konventix\Support\Actions\UpdateEscalationGroup;
use Konventix\Support\Data\EscalationGroupInputData;
use Konventix\Support\Queries\EscalationGroupsQuery;

/**
 * Operator console: the escalation groups (#495). Operator-level,
 * `support.manage-escalation`; a group of another operator answers 404
 * because the finder Query never returns it. The capability is checked
 * before the payload is validated, so a person who may not know the page
 * exists gets 403, not 422.
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
final class EscalationGroupAdminController
{
    public function store(Request $request, OperatorContext $operators, ActionDispatcher $dispatcher): RedirectResponse
    {
        // The probe logs a refusal (authorization.denied); canQuery would not.
        $dispatcher->query(EscalationGroupsQuery::class, $this->operatorId($operators));

        $data = EscalationGroupInputData::validateAndCreate($request->all());
        $dispatcher->dispatch(CreateEscalationGroup::class, $this->operatorId($operators), $data->name, $data->userIds);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group created.')]);

        return to_route('admin.support.escalation.index');
    }

    public function update(Request $request, OperatorContext $operators, ActionDispatcher $dispatcher, string $escalationGroup): RedirectResponse
    {
        $group = $dispatcher->query(EscalationGroupsQuery::class, $this->operatorId($operators))->whereKey($escalationGroup)->firstOrFail();

        $data = EscalationGroupInputData::validateAndCreate($request->all());
        $dispatcher->dispatch(UpdateEscalationGroup::class, $group, $data->name, $data->userIds);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group saved.')]);

        return to_route('admin.support.escalation.index');
    }

    public function destroy(OperatorContext $operators, ActionDispatcher $dispatcher, string $escalationGroup): RedirectResponse
    {
        $group = $dispatcher->query(EscalationGroupsQuery::class, $this->operatorId($operators))->whereKey($escalationGroup)->firstOrFail();

        $dispatcher->dispatch(DeleteEscalationGroup::class, $group);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group deleted.')]);

        return to_route('admin.support.escalation.index');
    }

    private function operatorId(OperatorContext $operators): string
    {
        return $operators->id() ?? abort(404);
    }
}
