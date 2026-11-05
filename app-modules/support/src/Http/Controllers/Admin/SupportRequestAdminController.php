<?php

declare(strict_types=1);

namespace Konventix\Support\Http\Controllers\Admin;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Messaging\Notices\NoticeStates;
use Konventix\Messaging\Notices\NoticeTimezone;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Support\Actions\AssignSupportRequest;
use Konventix\Support\Actions\MarkKnownIssue;
use Konventix\Support\Actions\MarkSupportRequestSeen;
use Konventix\Support\Actions\PostSupportMessage;
use Konventix\Support\Actions\SetExternalReference;
use Konventix\Support\Actions\TransitionSupportRequest;
use Konventix\Support\Data\SupportAssigneeInputData;
use Konventix\Support\Data\SupportAssigneeOptionData;
use Konventix\Support\Data\SupportExternalReferenceInputData;
use Konventix\Support\Data\SupportInboxRowData;
use Konventix\Support\Data\SupportKnownIssueInputData;
use Konventix\Support\Data\SupportMessageInputData;
use Konventix\Support\Data\SupportReporterAccountData;
use Konventix\Support\Data\SupportRequestDetailData;
use Konventix\Support\Data\SupportRequestMessageData;
use Konventix\Support\Data\SupportStateInputData;
use Konventix\Support\Enums\SupportCategory;
use Konventix\Support\Enums\SupportRequestState;
use Konventix\Support\Exceptions\InvalidSupportTransition;
use Konventix\Support\Links\SupportLinks;
use Konventix\Support\Lookups\TriageHolders;
use Konventix\Support\Notices\RequestNoticeSubject;
use Konventix\Support\Queries\ReporterContactQuery;
use Konventix\Support\Queries\SupportRequestQuery;
use Konventix\Support\Queries\SupportRequestsQuery;
use Konventix\Support\Queries\SupportRequestToTriageQuery;

#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class SupportRequestAdminController
{
    use HasDataTableQuery;

    /**
     * The inbox (design §9.1), newest first. Filter and state defaults are as
     * before (`open` unless the request says otherwise, the literal `all`
     * clears it; the brand filter defaults from the console selection and
     * `console` asks for the brandless reports — D-SEL-01).
     */
    public function index(Request $request, ActionDispatcher $dispatcher, UserDirectory $directory): Response
    {
        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['created_at', 'state'], default: 'created_at');

        if (! $request->filled('sort')) {
            $sort['direction'] = 'desc';
        }

        $scope = app(ConsoleScope::class);
        $brands = $scope->brands();

        // The console option asks for reports filed on no brand — a question
        // only a reader of every brand can ask (a brand user's own console
        // reports are folded into their brand's view instead).
        $offersConsoleFilter = $scope->allBrandsAllowed();

        $brandFilter = $this->resolveBrandFilter($request);
        $knownBrands = [...($offersConsoleFilter ? [SupportRequestsQuery::CONSOLE] : []), ...array_map(strval(...), array_values($brands->pluck('id')->all()))];

        $filters = [
            'state' => $this->resolveStateFilter($request),
            ...$this->resolveFilters($request, [
                'category' => SupportCategory::values(),
                'known_issue' => ['yes', 'no'],
            ]),
            'brand' => in_array($brandFilter, $knownBrands, true) ? $brandFilter : null,
            'assignee' => $this->resolveAssigneeFilter($request),
        ];
        $search = $request->filled('search') ? $request->string('search')->toString() : null;

        $requests = $dispatcher->query(SupportRequestsQuery::class, $filters, $search)
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        $brandNames = $brands->pluck('name', 'id');

        // One directory call for the page: the page's assignees and the
        // filter's options together.
        $optionIds = $dispatcher->query(SupportRequestsQuery::class)
            ->whereNotNull('assigned_to_user_id')
            ->distinct()
            ->pluck('assigned_to_user_id')
            ->map(strval(...))
            ->all();
        $assigneeOptions = $this->assigneeOptions($directory, array_values($optionIds));
        $assigneeNames = collect($assigneeOptions)->mapWithKeys(fn (SupportAssigneeOptionData $option): array => [$option->id => $option->name]);

        return Inertia::render('admin/support-requests/Index', [
            'requests' => $requests->through(fn ($row): SupportInboxRowData => SupportInboxRowData::ofRequest(
                $row,
                $this->brandLabel($row->filed_on_brand_id, $brandNames->all()),
                $row->assigned_to_user_id === null ? null : $assigneeNames->get($row->assigned_to_user_id),
            )),
            'assigneeOptions' => $assigneeOptions,
            'filters' => $this->currentFilters($request, $sort, $perPage, $filters),
            'states' => SupportRequestState::values(),
            'categories' => SupportCategory::values(),
            'brands' => $brands->map(fn ($brand): array => [
                'id' => (string) $brand->getKey(),
                'name' => $brand->name,
            ])->all(),
            'offersConsoleFilter' => $offersConsoleFilter,
            // No single row on the inbox: the flag reads the capability of the
            // writes' finder (R3).
            'canTriage' => $dispatcher->canQuery(SupportRequestToTriageQuery::class),
        ]);
    }

    /**
     * One report (design §9.2). Opening it as the first staff member moves
     * `received → seen` through `MarkSupportRequestSeen` — `ViewRequests`
     * only, so a viewer without triage keeps doing it — and the move is
     * audited, counted, and stops the unseen-age gauge for this report.
     *
     * The unmasked contact is fetched only for a holder of
     * `support.view-reporter-contact`, and recording the disclosure happens
     * in the same breath as fetching it (§10.8).
     */
    public function show(
        string $supportRequest,
        Request $request,
        ActionDispatcher $dispatcher,
        AuditRecorder $auditRecorder,
        SupportLinks $links,
        TriageHolders $triageHolders,
        UserDirectory $directory,
        NoticeStates $noticeStates,
        NoticeTimezone $noticeTimezone,
    ): Response {
        $model = $dispatcher->query(SupportRequestQuery::class, $supportRequest)->firstOrFail();

        if ($model->state === SupportRequestState::Received) {
            $dispatcher->dispatch(MarkSupportRequestSeen::class, $model, $this->actorId($request));
        }

        $messages = array_values($model->messages->map(SupportRequestMessageData::fromModel(...))->all());

        $context = $model->context;

        $holders = $triageHolders->forBrand($model->filed_on_brand_id);
        $assignees = $this->assigneeOptions($directory, [...$holders, ...($model->assigned_to_user_id === null ? [] : [$model->assigned_to_user_id])]);
        $assignedToName = collect($assignees)->firstWhere('id', $model->assigned_to_user_id)?->name;

        return Inertia::render('admin/support-requests/Show', [
            'detail' => SupportRequestDetailData::ofRequest(
                request: $model,
                brandLabel: $this->brandLabel($model->filed_on_brand_id),
                reporterContact: $this->reporterContact($dispatcher, $auditRecorder, (string) $model->getKey(), $model->email, $model->user_id, $model->filed_on_brand_id),
                messages: $messages,
                pageLogsUrl: $links->logsUrlFor($context->pageCorrelationId),
                submitLogsUrl: $links->logsUrlFor($context->submitCorrelationId),
                // The escalation's timeline is the request's notice on
                // Messaging's chain (#649 AP4, D-ESC-11), names included.
                noticeTimelines: $noticeStates->timelinesOf(RequestNoticeSubject::SUBJECT_TYPE, (string) $model->getKey(), $this->actorId($request)),
                assignedToName: $assignedToName,
                escalationTimezone: $noticeTimezone->for($model->filed_on_brand_id),
                reporterAccount: $this->reporterAccount($dispatcher, $directory, $request, $model->user_id),
            ),
            'assignees' => array_values(array_filter($assignees, fn (SupportAssigneeOptionData $option): bool => in_array($option->id, $holders, true))),
            // The assignee who no longer holds triage (deleted, role removed):
            // the picker shows them as a disabled option, not as "Unassigned".
            'formerAssignee' => $model->assigned_to_user_id === null || in_array($model->assigned_to_user_id, $holders, true)
                ? null
                : collect($assignees)->firstWhere('id', $model->assigned_to_user_id),
            'currentUserId' => $this->actorId($request),
            'canTriage' => $dispatcher->can(TransitionSupportRequest::class, $model),
        ]);
    }

    /**
     * `PATCH …/state`. A move the table of §4.3 forbids is a refusal, not a
     * crash: it becomes a 422 on the `state` field.
     */
    public function updateState(
        string $supportRequest,
        SupportStateInputData $data,
        Request $request,
        ActionDispatcher $dispatcher,
    ): RedirectResponse {
        $model = $this->findForTriage($dispatcher, $supportRequest);

        try {
            $dispatcher->dispatch(TransitionSupportRequest::class, $model, $data->state, $this->actorId($request));
        } catch (InvalidSupportTransition $exception) {
            throw ValidationException::withMessages(['state' => $exception->getMessage()]);
        }

        return $this->done(__('Moved to :state.', ['state' => $data->state->label()]));
    }

    /**
     * `PATCH …/assignee`. Null hands the report back to the pile; the
     * "assignee holds triage" check and the audit are the Action's.
     */
    public function updateAssignee(
        string $supportRequest,
        SupportAssigneeInputData $data,
        ActionDispatcher $dispatcher,
    ): RedirectResponse {
        $model = $this->findForTriage($dispatcher, $supportRequest);

        $dispatcher->dispatch(AssignSupportRequest::class, $model, $data->assignedToUserId);

        return $this->done($data->assignedToUserId === null ? __('Assignment cleared.') : __('Assigned.'));
    }

    /**
     * `PATCH …/known-issue`. The one write here that changes what an
     * unrelated visitor sees, which is why it carries its own event.
     */
    public function updateKnownIssue(
        string $supportRequest,
        SupportKnownIssueInputData $data,
        Request $request,
        ActionDispatcher $dispatcher,
    ): RedirectResponse {
        $model = $this->findForTriage($dispatcher, $supportRequest);

        $dispatcher->dispatch(
            MarkKnownIssue::class,
            request: $model,
            isKnownIssue: $data->isKnownIssue,
            notice: $data->knownIssueNotice,
            actorUserId: (string) $this->actorId($request),
        );

        return $this->done($data->isKnownIssue
            ? __('Marked as a known issue; the report dialog will say so.')
            : __('No longer a known issue.'));
    }

    /**
     * `PATCH …/external-reference`. Free text by the SPEC's scope ceiling —
     * a deep link into whatever tracker the operator really works in, never
     * an integration. The audit is the Action's.
     */
    public function updateExternalReference(
        string $supportRequest,
        SupportExternalReferenceInputData $data,
        ActionDispatcher $dispatcher,
    ): RedirectResponse {
        $model = $this->findForTriage($dispatcher, $supportRequest);

        $dispatcher->dispatch(SetExternalReference::class, $model, $data->externalReference);

        return $this->done(__('External reference saved.'));
    }

    /**
     * `POST …/messages`. An internal note or a reply the reporter will read
     * — the form says which.
     */
    public function storeMessage(
        string $supportRequest,
        SupportMessageInputData $data,
        Request $request,
        ActionDispatcher $dispatcher,
    ): RedirectResponse {
        $model = $this->findForTriage($dispatcher, $supportRequest);

        $dispatcher->dispatch(
            PostSupportMessage::class,
            request: $model,
            visibility: $data->visibility,
            body: $data->body,
            authorUserId: $this->actorId($request),
        );

        return $this->done($data->visibility->isVisibleToReporter()
            ? __('Reply added to the thread.')
            : __('Internal note added.'));
    }

    /**
     * `me`, `none` or an account id; anything else is no filter, the way
     * `resolveFilters()` drops a value outside its allowed list.
     */
    private function resolveAssigneeFilter(Request $request): ?string
    {
        $value = $request->string('assignee')->toString();

        return in_array($value, ['me', 'none'], true) || Str::isUlid($value) ? $value : null;
    }

    /**
     * The accounts named once, sorted by name with deleted accounts (null
     * name) last. One directory call for the whole batch.
     *
     * @param  list<string>  $ids
     * @return list<SupportAssigneeOptionData>
     */
    private function assigneeOptions(UserDirectory $directory, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $names = $directory->namesFor($ids);

        $options = array_map(fn (string $id): SupportAssigneeOptionData => new SupportAssigneeOptionData(
            $id,
            $names[$id]['name'] ?? null,
            $names[$id]['email'] ?? null,
        ), $ids);

        usort($options, fn (SupportAssigneeOptionData $a, SupportAssigneeOptionData $b): int => match (true) {
            $a->name === null && $b->name === null => strcmp($a->id, $b->id),
            $a->name === null => 1,
            $b->name === null => -1,
            default => strcasecmp($a->name, $b->name) ?: strcmp($a->id, $b->id),
        });

        return $options;
    }

    /**
     * Absent → the open pile; the literal `all` → no state filter at all;
     * anything else → that state, or the open pile when it is not one.
     */
    private function resolveStateFilter(Request $request): ?string
    {
        if (! $request->has('state')) {
            return SupportRequestsQuery::OPEN;
        }

        $value = $request->string('state')->toString();

        if ($value === '' || $value === 'all') {
            return null;
        }

        return in_array($value, [SupportRequestsQuery::OPEN, ...SupportRequestState::values()], true)
            ? $value
            : SupportRequestsQuery::OPEN;
    }

    /**
     * The brand host a report arrived on, or `Console` for one filed on the
     * operator host — in the reader's language (ADR-0068).
     *
     * @param  array<string, string>|null  $names  pre-fetched names, for the list; null fetches the one
     */
    private function brandLabel(?string $brandId, ?array $names = null): string
    {
        if ($brandId === null) {
            return __('Console');
        }

        if ($names !== null) {
            return $names[$brandId] ?? $brandId;
        }

        return app(ConsoleScope::class)->brandNames()[$brandId] ?? $brandId;
    }

    /**
     * The unmasked reporter, for a holder of `support.view-reporter-contact`
     * only — and recorded every single time (§10.8).
     *
     * The address of a guest, or the ULID of an account, which is all the page
     * shows when `reporterAccount()` cannot name that account.
     */
    private function reporterContact(
        ActionDispatcher $dispatcher,
        AuditRecorder $auditRecorder,
        string $requestId,
        ?string $email,
        ?string $userId,
        ?string $brandId,
    ): ?string {
        if (! $dispatcher->canQuery(ReporterContactQuery::class)) {
            return null;
        }

        $contact = $email ?? $userId;

        if ($contact === null) {
            return null;
        }

        $auditRecorder->record(
            action: 'support.reporter-contact.viewed',
            subjectId: $requestId,
            brandId: $brandId,
            context: ['kind' => $email !== null ? 'email' : 'account'],
        );

        return $contact;
    }

    /**
     * A signed-in reporter as a person (#658): same capability as the contact,
     * and the disclosure `reporterContact()` records covers it. Only within the
     * reader's reach, and the link only for a reader who may open the users page,
     * as on the message log (#486). The capability is Identity's.
     */
    private function reporterAccount(
        ActionDispatcher $dispatcher,
        UserDirectory $directory,
        Request $request,
        ?string $userId,
    ): ?SupportReporterAccountData {
        if ($userId === null || ! $dispatcher->canQuery(ReporterContactQuery::class)) {
            return null;
        }

        $scope = app(ConsoleScope::class);
        $account = $directory->namesFor([$userId], $scope->allBrandsAllowed() ? null : $scope->brandIds())[$userId] ?? null;

        if ($account === null) {
            return null;
        }

        $viewer = $request->user();

        return new SupportReporterAccountData(
            name: $account['name'],
            username: $account['username'],
            url: $viewer !== null && Actor::fromPrincipal($viewer)->can('identity.view-users')
                ? route('admin.users.edit', ['user' => $userId], false)
                : null,
        );
    }

    /**
     * The request a write acts on: the finder carries the write's own
     * capability (403 first) and narrows to the console scope (404 for a
     * request outside it).
     */
    private function findForTriage(ActionDispatcher $dispatcher, string $supportRequest): Model
    {
        return $dispatcher->query(SupportRequestToTriageQuery::class, $supportRequest)->firstOrFail();
    }

    private function actorId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return $id === null ? null : (string) $id;
    }

    private function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
