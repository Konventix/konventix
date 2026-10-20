<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Konventix\Compliance\Actions\ApproveConsentWithdrawal;
use Konventix\Compliance\Actions\DownloadSubjectExport;
use Konventix\Compliance\Actions\RedispatchSubjectRequest;
use Konventix\Compliance\Actions\RefuseSubjectRequest;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Compliance\Models\DataSubjectRequestResponse;
use Konventix\Compliance\Queries\SubjectRequestsQuery;
use Konventix\Compliance\Support\SubjectRequestConsoleReader;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Users\UserDirectory;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Operator console: the data subject request queue (ADR-0029).
 *
 * Three capabilities, and the split is the point of the module. Seeing that
 * a request exists (`ViewSubjectRequests`) is not the same as acting on it
 * (`HandleSubjectRequests`), and neither is the same as reading what came
 * back (`DownloadSubjectExport`) — that archive is every module's answer
 * about one person, so an operator who runs the queue is not automatically
 * allowed to read its contents (SPEC "Capabilities").
 *
 * Requests are brand-owned and the admin host hardens `BrandScope` to zero
 * rows (ADR-0029), so every query escapes it deliberately — the per-module
 * response rows included, which are read through their own model rather than
 * an eager-loaded relation for exactly that reason (.ai/rules).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class SubjectRequestController
{
    use HasDataTableQuery;

    public function index(Request $request, ConsoleScope $scope, UserDirectory $users, ActionDispatcher $dispatcher, SubjectRequestConsoleReader $reader): Response
    {
        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort(
            $request,
            allowedSorts: ['deadline_at', 'created_at', 'state', 'type'],
            default: 'deadline_at',
        );

        $state = $this->filterValue($request, 'state', array_column(DataSubjectRequestState::cases(), 'value'));
        $type = $this->filterValue($request, 'type', array_column(DataSubjectRequestType::cases(), 'value'));

        // D-SEL-01: the brand filter defaults from the console selection; it
        // narrows by the brand the request was filed on.
        $brand = $this->resolveBrandFilter($request);

        $reach = $scope->allBrandsAllowed() ? null : $scope->brandIds();

        $search = $request->filled('search') ? $request->string('search')->trim()->toString() : null;
        $personIds = $search === null ? [] : array_column($users->search($search, $reach, 50), 'id');

        $requests = $dispatcher->query(SubjectRequestsQuery::class, $brand, $state, $type, $search, $personIds)
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        $brandNames = $scope->brandNames();

        $people = $users->namesFor(
            array_values(array_unique(array_filter($requests->getCollection()->pluck('subject_id')->all()))),
            $reach,
        );

        $pending = $reader->openModuleCounts(array_values(array_map(strval(...), $requests->getCollection()->pluck('id')->all())));

        return Inertia::render('admin/subject-requests/Index', [
            'requests' => $requests->through(fn (DataSubjectRequest $subjectRequest): array => [
                'id' => $subjectRequest->getKey(),
                // An email-only subject has no ULID (ADR-0050 §3) — the
                // address is the only identity there is to show.
                'subjectId' => $subjectRequest->subject_id ?? $subjectRequest->subject_email,
                'subjectName' => $people[$subjectRequest->subject_id ?? '']['name'] ?? null,
                'subjectEmail' => $subjectRequest->subject_email ?? ($people[$subjectRequest->subject_id ?? '']['email'] ?? null),
                'brandName' => $brandNames[$subjectRequest->filed_on_brand_id] ?? '—',
                'type' => $subjectRequest->type->value,
                'state' => $subjectRequest->state->value,
                'deadlineAt' => $subjectRequest->deadline_at->toDateString(),
                // Days left rather than a date the reader has to subtract:
                // the statutory clock is the whole reason this queue exists.
                'daysLeft' => (int) now()->startOfDay()->diffInDays($subjectRequest->deadline_at->startOfDay(), false),
                'openModules' => (int) ($pending[$subjectRequest->getKey()] ?? 0),
            ]),
            'states' => array_column(DataSubjectRequestState::cases(), 'value'),
            'types' => array_column(DataSubjectRequestType::cases(), 'value'),
            'brands' => $this->brandOptions(),
            'filters' => [
                ...$this->currentFilters($request, $sort, $perPage, ['brand' => $brand]),
                'state' => $state,
                'type' => $type,
            ],
        ]);
    }

    public function show(Request $request, string $subjectRequest, GdprHandlerRegistry $registry, ConsoleScope $scope, UserDirectory $users, ActionDispatcher $dispatcher): Response
    {
        $model = $this->find($dispatcher, $subjectRequest);

        $person = $model->subject_id === null
            ? null
            : $users->namesFor([$model->subject_id], $scope->allBrandsAllowed() ? null : $scope->brandIds())[$model->subject_id] ?? null;

        $responses = $model->responses()->orderBy('module')->get();

        // Modules that registered a handler *after* this request opened have
        // no row of their own. Showing them as missing is the honest answer:
        // the fan-out never addressed them, and a re-dispatch is what fixes
        // it. A ConsentWithdrawal request never seeded any per-module rows
        // in the first place (OpenSubjectRequest gates that loop for this
        // type, ADR-0050 §8) — diffing against the full registry here would
        // falsely claim every module was never addressed, when none was
        // ever owed a response.
        $missing = $model->type === DataSubjectRequestType::ConsentWithdrawal
            ? []
            : array_values(array_diff(
                $registry->moduleNames(),
                $responses->pluck('module')->all(),
            ));

        $actor = Actor::fromPrincipal($request->user());

        return Inertia::render('admin/subject-requests/Show', [
            'request' => [
                'id' => $model->getKey(),
                'subjectId' => $model->subject_id ?? $model->subject_email,
                'subjectName' => $person['name'] ?? null,
                'subjectEmail' => $model->subject_email ?? ($person['email'] ?? null),
                'brandName' => $scope->brandNames()[$model->filed_on_brand_id] ?? '—',
                'type' => $model->type->value,
                'state' => $model->state->value,
                'mode' => $model->mode?->value,
                // Instants as ISO 8601 with the offset (#243): the page renders them
                // in the reader's own zone, and an offsetless string would be read
                // as their local clock and then shifted again.
                //
                // The statutory deadline is the exception: it is a day (Art.
                // 12(3), `OpenSubjectRequest`), so it goes out as one and is
                // printed with `formatCalendarDate()`. Sent as an instant it
                // moved with the reader and the console named a different day
                // from the mail (branch review finding 16).
                'deadlineAt' => $model->deadline_at->toDateString(),
                'openedAt' => $model->created_at?->toIso8601String(),
                'closedAt' => $model->closed_at?->toIso8601String(),
                'reasonCode' => $model->reason_code,
                'archiveExpiresAt' => $model->archive_expires_at?->toIso8601String(),
                'archiveAvailable' => $model->hasDownloadableArchive(),
            ],
            'responses' => $responses->map(fn (DataSubjectRequestResponse $response): array => [
                'module' => $response->module,
                'state' => $response->state->value,
                'respondedAt' => $response->responded_at?->toIso8601String(),
            ])->all(),
            'missingModules' => $missing,
            'canHandle' => $actor->can(RefuseSubjectRequest::capability()),
            'canDownload' => $actor->can(DownloadSubjectExport::capability()),
        ]);
    }

    /**
     * Re-runs the whole fan-out (`RedispatchSubjectRequest`), not just the
     * modules that failed: Compliance cannot know which of a module's rows a
     * handler already touched, which is why handlers must be idempotent.
     */
    public function redispatch(string $subjectRequest, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(RedispatchSubjectRequest::class, $this->find($dispatcher, $subjectRequest));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Fan-out re-dispatched.')]);

        return back();
    }

    public function refuse(Request $request, string $subjectRequest, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->find($dispatcher, $subjectRequest);

        // The capability before the body, as the gate was: a person without
        // it gets 403, not a validation redirect.
        $dispatcher->assertAllowed(RefuseSubjectRequest::class, $model);

        $validated = $request->validate(['reasonCode' => ['required', 'string', 'max:100']]);

        $dispatcher->dispatch(RefuseSubjectRequest::class, $model, $validated['reasonCode']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Request refused.')]);

        return back();
    }

    /**
     * Accepts a ConsentWithdrawal request: withdraws the named consent
     * through the same write the self-service path uses, without re-entering
     * the lawful-basis guard, and closes the request Fulfilled (ADR-0050
     * §7/§8, controller rulings 1-2). Same capability as refuse — accepting
     * and refusing are the two ways a handler resolves a request.
     */
    public function acceptConsentWithdrawal(string $subjectRequest, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $this->find($dispatcher, $subjectRequest);

        try {
            $dispatcher->dispatch(ApproveConsentWithdrawal::class, $model);
        } catch (InvalidArgumentException $exception) {
            // Wrong type or wrong state (a refused or non-ConsentWithdrawal
            // request) is a validation problem the operator can see and act
            // on, not a server error. The two messages the Action throws are
            // catalog keys, so the operator reads them in their own language.
            throw ValidationException::withMessages(['request' => __($exception->getMessage())]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Withdrawal accepted.')]);

        return back();
    }

    public function download(string $subjectRequest, ActionDispatcher $dispatcher): StreamedResponse
    {
        $model = $this->find($dispatcher, $subjectRequest);

        abort_unless($model->hasDownloadableArchive(), 404);

        // The Action records the download (the most privileged read in the
        // application emits no domain event) and returns the request it
        // audited; the controller streams its archive.
        $model = $dispatcher->dispatch(DownloadSubjectExport::class, $model);

        return Storage::disk((string) $model->archive_disk)
            ->download((string) $model->archive_path, "subject-export-{$model->getKey()}.json");
    }

    private function find(ActionDispatcher $dispatcher, string $subjectRequest): DataSubjectRequest
    {
        /** @var DataSubjectRequest */
        return $dispatcher->query(SubjectRequestsQuery::class)->whereKey($subjectRequest)->firstOrFail();
    }

    /**
     * @param  list<string>  $allowed
     */
    private function filterValue(Request $request, string $key, array $allowed): ?string
    {
        $value = $request->string($key)->toString();

        return in_array($value, $allowed, true) ? $value : null;
    }
}
