<?php

declare(strict_types=1);

namespace Konventix\Messaging\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Messaging\Actions\CreateNoticeGroup;
use Konventix\Messaging\Actions\DeleteNoticeGroup;
use Konventix\Messaging\Actions\UpdateNoticeGroup;
use Konventix\Messaging\Data\NoticeGroupInputData;
use Konventix\Messaging\Queries\NoticeGroupsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The notice groups card of the chains page (#649 AP3; Support's escalation
 * groups, #495): create, save and delete one group at a time, under
 * `messaging.manage-notice-chains`. A group of another operator is a 404,
 * because it is found through `NoticeGroupsQuery` first. Every answer goes
 * back to the chains page, on the type the person was looking at.
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
final class NoticeGroupAdminController
{
    public function store(Request $request, OperatorContext $operators, ActionDispatcher $dispatcher): RedirectResponse
    {
        // The probe logs a refusal (authorization.denied); canQuery would not.
        $dispatcher->query(NoticeGroupsQuery::class, $this->operatorId($operators));

        $data = NoticeGroupInputData::validateAndCreate($request->all());
        $dispatcher->dispatch(CreateNoticeGroup::class, $this->operatorId($operators), $data->name, $data->userIds);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group created.')]);

        return $this->back($request);
    }

    public function update(Request $request, OperatorContext $operators, ActionDispatcher $dispatcher, string $noticeGroup): RedirectResponse
    {
        $group = $dispatcher->query(NoticeGroupsQuery::class, $this->operatorId($operators))->whereKey($noticeGroup)->firstOrFail();

        $data = NoticeGroupInputData::validateAndCreate($request->all());
        $dispatcher->dispatch(UpdateNoticeGroup::class, $group, $data->name, $data->userIds);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group saved.')]);

        return $this->back($request);
    }

    public function destroy(Request $request, OperatorContext $operators, ActionDispatcher $dispatcher, string $noticeGroup): RedirectResponse
    {
        $group = $dispatcher->query(NoticeGroupsQuery::class, $this->operatorId($operators))->whereKey($noticeGroup)->firstOrFail();

        $dispatcher->dispatch(DeleteNoticeGroup::class, $group);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group deleted.')]);

        return $this->back($request);
    }

    private function back(Request $request): RedirectResponse
    {
        $type = $request->query('type');

        return to_route('admin.notifications.chains.index', is_string($type) && $type !== '' ? ['type' => $type] : []);
    }

    private function operatorId(OperatorContext $operators): string
    {
        return $operators->id() ?? abort(404);
    }
}
