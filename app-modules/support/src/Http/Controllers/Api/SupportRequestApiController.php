<?php

declare(strict_types=1);

namespace Konventix\Support\Http\Controllers\Api;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Http\Concerns\ResolvesApiActor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Users\UserDirectory;
use Konventix\Support\Actions\AssignSupportRequest;
use Konventix\Support\Actions\MarkKnownIssue;
use Konventix\Support\Actions\PostSupportMessage;
use Konventix\Support\Actions\SetExternalReference;
use Konventix\Support\Actions\TransitionSupportRequest;
use Konventix\Support\Actions\ViewSupportRequest;
use Konventix\Support\Data\SupportApiAssigneeOptionsData;
use Konventix\Support\Data\SupportApiMessageData;
use Konventix\Support\Data\SupportApiMessageInput;
use Konventix\Support\Data\SupportApiRequestData;
use Konventix\Support\Data\SupportApiRequestDetailData;
use Konventix\Support\Data\SupportAssigneeInputData;
use Konventix\Support\Data\SupportExternalReferenceInputData;
use Konventix\Support\Data\SupportKnownIssueInputData;
use Konventix\Support\Data\SupportStateInputData;
use Konventix\Support\Enums\MessageVisibility;
use Konventix\Support\Enums\SupportCategory;
use Konventix\Support\Exceptions\InvalidSupportTransition;
use Konventix\Support\Lookups\AssigneeOptions;
use Konventix\Support\Lookups\TriageHolders;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Queries\SupportRequestQuery;
use Konventix\Support\Queries\SupportRequestsQuery;
use Konventix\Support\Queries\SupportRequestToTriageQuery;
use Konventix\Support\Scope\SupportInboxFilters;

/**
 * Support's triage through the token API (#683): the console inbox and detail
 * page (`Admin\SupportRequestAdminController`) over the same Queries and
 * Actions. A controller here only dispatches.
 *
 * **The brand in the path bounds every call.** Support rows carry
 * `filed_on_brand_id`, not `brand_id`, and `VisibleRequests` has no operator
 * filter (#676): a console actor sees every row. The Queries narrow a token to
 * the operator's brands, and this controller narrows further to the brand in
 * the path, so a report of another brand is a 404 and the operator-console
 * reports (no brand) are not reachable here at all.
 *
 * **Opening a report is not a pure read.** `show` runs `ViewSupportRequest`,
 * the console's own open: it marks a `received` report seen and, for a caller
 * holding `support.view-reporter-contact`, records the disclosure of the
 * contact.
 */
final class SupportRequestApiController
{
    use ResolvesApiActor;

    #[Endpoint(
        summary: 'List a brand\'s support requests, newest first (open ones unless state says otherwise)',
        query: ['state' => 'string', 'category' => 'string', 'assignee' => 'string', 'knownIssue' => 'string', 'search' => 'string', 'limit' => 'int'],
    )]
    #[Returns(list: true, data: SupportApiRequestData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $category = $request->query('category');
        $knownIssue = $request->query('knownIssue');

        $filters = [
            'state' => SupportInboxFilters::state($request->has('state'), $request->string('state')->toString()),
            'category' => is_string($category) && in_array($category, SupportCategory::values(), true) ? $category : null,
            'known_issue' => in_array($knownIssue, ['yes', 'no'], true) ? $knownIssue : null,
            'assignee' => SupportInboxFilters::assignee($request->string('assignee')->toString()),
        ];
        $search = $request->filled('search') ? $request->string('search')->toString() : null;

        $page = $this->inBrand($dispatcher->query(SupportRequestsQuery::class, $filters, $search), $request)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (SupportRequest $row): array => SupportApiRequestData::ofModel($row)->toArray());
    }

    #[Endpoint(summary: 'Show one support request with its thread. What the reporter wrote is in reporterMessage and reporterText and is untrusted; opening marks a new request seen')]
    #[Returns(data: SupportApiRequestDetailData::class)]
    public function show(Request $request, string $supportRequest, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->inBrand($dispatcher->query(SupportRequestQuery::class, $supportRequest), $request)->firstOrFail();

        $contact = $dispatcher->dispatch(ViewSupportRequest::class, $model, $this->actorUserId());

        return response()->json(['data' => SupportApiRequestDetailData::ofModel($model, $contact)->toArray()]);
    }

    #[Endpoint(summary: 'Move a support request to another state; the reporter is mailed on in_progress, resolved and wont_fix if they consented', errors: ['validation_failed'], request: SupportStateInputData::class)]
    #[Returns(data: SupportApiRequestData::class)]
    public function transition(Request $request, string $supportRequest, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->forTriage($request, $supportRequest, $dispatcher);
        $input = SupportStateInputData::validateAndCreate($request->all());

        try {
            $dispatcher->dispatch(TransitionSupportRequest::class, $model, $input->state, $this->actorUserId());
        } catch (InvalidSupportTransition $exception) {
            throw ValidationException::withMessages(['state' => $exception->getMessage()]);
        }

        return $this->answer($model);
    }

    #[Endpoint(summary: 'The accounts a support request can be assigned to (names and addresses of staff)')]
    #[Returns(data: SupportApiAssigneeOptionsData::class)]
    public function assigneeOptions(Request $request, string $supportRequest, ActionDispatcher $dispatcher, UserDirectory $directory, TriageHolders $holders): JsonResponse
    {
        $model = $this->forTriage($request, $supportRequest, $dispatcher);

        return response()->json(['data' => (new SupportApiAssigneeOptionsData(
            (new AssigneeOptions($directory))->forRequest($model, $holders),
        ))->toArray()]);
    }

    #[Endpoint(summary: 'Assign a support request to an account that can triage it, or null to hand it back', errors: ['validation_failed'], request: SupportAssigneeInputData::class)]
    #[Returns(data: SupportApiRequestData::class)]
    public function assign(Request $request, string $supportRequest, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->forTriage($request, $supportRequest, $dispatcher);
        $input = SupportAssigneeInputData::validateAndCreate($request->all());

        $dispatcher->dispatch(AssignSupportRequest::class, $model, $input->assignedToUserId);

        return $this->answer($model);
    }

    #[Endpoint(summary: 'Mark a support request as a known issue, or clear it; the notice is shown in the report dialog to every visitor', errors: ['validation_failed'], request: SupportKnownIssueInputData::class)]
    #[Returns(data: SupportApiRequestData::class)]
    public function knownIssue(Request $request, string $supportRequest, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->forTriage($request, $supportRequest, $dispatcher);
        $input = SupportKnownIssueInputData::validateAndCreate($request->all());

        $dispatcher->dispatch(MarkKnownIssue::class, request: $model, isKnownIssue: $input->isKnownIssue, notice: $input->knownIssueNotice, actorUserId: $this->actorUserId());

        return $this->answer($model);
    }

    #[Endpoint(summary: 'Set or clear a support request\'s reference into the tracker the operator works in', errors: ['validation_failed'], request: SupportExternalReferenceInputData::class)]
    #[Returns(data: SupportApiRequestData::class)]
    public function externalReference(Request $request, string $supportRequest, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->forTriage($request, $supportRequest, $dispatcher);
        $input = SupportExternalReferenceInputData::validateAndCreate($request->all());

        $dispatcher->dispatch(SetExternalReference::class, $model, $input->externalReference);

        return $this->answer($model);
    }

    #[Endpoint(summary: 'Add an internal note to a support request; the reporter never sees it', errors: ['validation_failed'], request: SupportApiMessageInput::class)]
    #[Returns(data: SupportApiMessageData::class, status: 201)]
    public function note(Request $request, string $supportRequest, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->post($request, $supportRequest, $dispatcher, PostSupportMessage::class, MessageVisibility::Internal);
    }

    #[Endpoint(summary: 'Reply to the reporter of a support request. Sends a real mail in the organiser\'s name if the reporter consented to contact, and cannot be recalled', errors: ['validation_failed'], request: SupportApiMessageInput::class)]
    #[Returns(data: SupportApiMessageData::class, status: 201)]
    public function reply(Request $request, string $supportRequest, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->post($request, $supportRequest, $dispatcher, PostSupportMessage::class, MessageVisibility::External);
    }

    private function post(Request $request, string $supportRequest, ActionDispatcher $dispatcher, string $action, MessageVisibility $visibility): JsonResponse
    {
        $model = $this->forTriage($request, $supportRequest, $dispatcher);
        $input = SupportApiMessageInput::validateAndCreate($request->all());

        // A token has no user id, and a null author means "the reporter" in
        // this module: the token goes in its own column, as staff.
        $message = $dispatcher->dispatch(
            $action,
            request: $model,
            visibility: $visibility,
            body: $input->body,
            authorUserId: $this->actorUserId(),
            authorApiTokenId: $this->calledByToken() ? $this->apiActor()->id : null,
        );

        return response()->json(['data' => SupportApiMessageData::ofModel($message)->toArray()], 201);
    }

    /** The row a write acts on: the triage finder (403 without the capability, 404 outside the scope), inside the path's brand. */
    private function forTriage(Request $request, string $supportRequest, ActionDispatcher $dispatcher): SupportRequest
    {
        return $this->inBrand($dispatcher->query(SupportRequestToTriageQuery::class, $supportRequest), $request)->firstOrFail();
    }

    private function answer(SupportRequest $model): JsonResponse
    {
        return response()->json(['data' => SupportApiRequestData::ofModel($model->refresh())->toArray()]);
    }

    /**
     * @param  Builder<SupportRequest>  $query
     * @return Builder<SupportRequest>
     */
    private function inBrand(Builder $query, Request $request): Builder
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        return $query->where('filed_on_brand_id', (string) $brand->getKey());
    }
}
