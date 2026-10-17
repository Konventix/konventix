<?php

declare(strict_types=1);

namespace Konventix\Support\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Support\Actions\DeleteEscalationGroup;
use Konventix\Support\Actions\SaveEscalationGroup;
use Konventix\Support\Data\EscalationGroupInputData;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Models\SupportEscalationGroup;

/**
 * Operator console: the escalation groups (#495). Operator-level,
 * `support.manage-escalation`, authorized first on every action; a group of
 * another operator answers 404.
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
final class EscalationGroupAdminController
{
    public function store(Request $request, OperatorContext $operators, SaveEscalationGroup $save): RedirectResponse
    {
        Gate::authorize(Permission::ManageEscalation->value);

        $data = EscalationGroupInputData::validateAndCreate($request->all());
        $save->create($this->operatorId($operators), $data->name, $data->userIds);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group created.')]);

        return to_route('admin.support.escalation.index');
    }

    public function update(Request $request, OperatorContext $operators, SupportEscalationGroup $escalationGroup, SaveEscalationGroup $save): RedirectResponse
    {
        Gate::authorize(Permission::ManageEscalation->value);
        abort_unless($escalationGroup->operator_id === $this->operatorId($operators), 404);

        $data = EscalationGroupInputData::validateAndCreate($request->all());
        $save->update($escalationGroup, $data->name, $data->userIds);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group saved.')]);

        return to_route('admin.support.escalation.index');
    }

    public function destroy(OperatorContext $operators, SupportEscalationGroup $escalationGroup, DeleteEscalationGroup $delete): RedirectResponse
    {
        Gate::authorize(Permission::ManageEscalation->value);
        abort_unless($escalationGroup->operator_id === $this->operatorId($operators), 404);

        $delete->handle($escalationGroup);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group deleted.')]);

        return to_route('admin.support.escalation.index');
    }

    private function operatorId(OperatorContext $operators): string
    {
        return $operators->id() ?? abort(404);
    }
}
