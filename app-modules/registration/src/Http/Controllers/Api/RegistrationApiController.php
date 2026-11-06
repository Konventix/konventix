<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Api;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Http\Concerns\ResolvesApiActor;
use Konventix\Registration\Actions\BulkApproveRegistrations;
use Konventix\Registration\Actions\DecideEntryConditionAssertion;
use Konventix\Registration\Data\DecideEntryConditionData;
use Konventix\Registration\Data\EntryConditionAssertionData;
use Konventix\Registration\Data\RegistrationApiData;
use Konventix\Registration\Data\RegistrationBulkApprovalData;
use Konventix\Registration\Data\RegistrationDetailApiData;
use Konventix\Registration\Data\RegistrationEventStatsData;
use Konventix\Registration\Enums\EntryConditionAssertionState;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Lookups\RegistrantDirectory;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\EntryConditionAssertion;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Queries\ApiEventQuery;
use Konventix\Registration\Queries\EventRegistrationStatsQuery;
use Konventix\Registration\Queries\RegistrationEntryConditionsQuery;
use Konventix\Registration\Queries\RegistrationsQuery;
use Konventix\Registration\Stats\EventRegistrationStats;
use RuntimeException;

/**
 * The token API's registrations (#738): the console's list, detail, bulk
 * approval and entry-condition decision (`Admin\RegistrationAdminController`)
 * over the same Queries and Actions. A registration is found through
 * `RegistrationsQuery` inside the path's brand, so another brand's row is a
 * 404; every write goes through the dispatcher. The list and the detail
 * return people's data and are audited as personal-data reads.
 *
 * Not here, on purpose: `reduce-quantity` (it returns money through Commerce,
 * and waits for the per-token money limit, #743) and the CSV export (a file).
 */
final class RegistrationApiController
{
    use ResolvesApiActor;

    #[Endpoint(summary: 'Registration figures of an event: counts by status, sales curve, sold against capacity per type')]
    #[Returns(data: RegistrationEventStatsData::class)]
    public function stats(string $event, ActionDispatcher $dispatcher, EventRegistrationStats $stats): JsonResponse
    {
        $summary = $dispatcher->query(ApiEventQuery::class, $event)->firstOrFail();

        return response()->json(['data' => RegistrationEventStatsData::fromStats(
            $stats->forEvent($dispatcher->query(EventRegistrationStatsQuery::class, $summary->event_id), $summary->event_id),
        )->toArray()]);
    }

    #[Endpoint(
        summary: 'List the registrations of a brand, newest first',
        errors: ['validation_failed'],
        query: ['event' => 'string', 'status' => 'string', 'condition' => 'string', 'checkout' => 'string', 'search' => 'string'],
    )]
    #[Returns(list: true, data: RegistrationApiData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher, RegistrantDirectory $directory): JsonResponse
    {
        $filters = $request->validate([
            'event' => ['nullable', 'ulid'],
            'status' => ['nullable', Rule::enum(RegistrationStatus::class)],
            // The entry-condition state, or `none` for "declared nothing" (spec §9.1).
            'condition' => ['nullable', Rule::in([...array_column(EntryConditionAssertionState::cases(), 'value'), 'none'])],
            // D-CHK-05: abandoned checkouts are hidden unless asked for.
            'checkout' => ['nullable', Rule::in(['abandoned'])],
            'search' => ['nullable', 'string', 'max:200'],
        ]);

        $page = $dispatcher->query(
            RegistrationsQuery::class,
            [$this->brandId($request)],
            [
                'event' => $filters['event'] ?? null,
                'status' => $filters['status'] ?? null,
                'condition' => $filters['condition'] ?? null,
                'checkout' => $filters['checkout'] ?? null,
            ],
            $filters['search'] ?? null,
        )
            ->orderByDesc('submitted_at')
            ->orderByDesc('registrations.id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        $registrants = $directory->byIds(array_values(array_unique($page->getCollection()->pluck('registrant_user_id')->all())));

        return ListEnvelope::from($page, fn (Registration $registration): array => RegistrationApiData::ofModel($registration, $registrants->get($registration->registrant_user_id))->toArray());
    }

    #[Endpoint(summary: 'One registration with its billing fields and the entry-condition declarations it rests on')]
    #[Returns(data: RegistrationDetailApiData::class)]
    public function show(Request $request, string $registration, ActionDispatcher $dispatcher, RegistrantDirectory $directory): JsonResponse
    {
        $model = $this->registration($request, $dispatcher, $registration);

        return response()->json(['data' => RegistrationDetailApiData::ofRegistration(
            $model,
            $directory->byIds([$model->registrant_user_id])->get($model->registrant_user_id),
            EntryConditionAssertionData::listFor($dispatcher->query(RegistrationEntryConditionsQuery::class, $model)->get()),
        )->toArray()]);
    }

    #[Endpoint(
        summary: 'Approve submitted registrations; the buyers are mailed',
        errors: ['validation_failed'],
        requestShape: ['ids' => 'string[]'],
    )]
    #[Returns(data: RegistrationBulkApprovalData::class)]
    public function approve(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        // Asked first, as the console does: a token without `view-registrations` is a 403 before any validation.
        $candidates = $dispatcher->query(RegistrationsQuery::class, [$this->brandId($request)]);

        /** @var array{ids: list<string>} $validated */
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['ulid'],
        ]);
        $ids = array_values(array_unique($validated['ids']));

        $found = $candidates->whereKey($ids)->get()->keyBy(fn (Registration $registration): string => (string) $registration->getKey());
        $skipped = array_values(array_diff($ids, $found->keys()->all()));
        $approved = [];

        if ($found->isNotEmpty()) {
            $result = $dispatcher->dispatch(BulkApproveRegistrations::class, array_values($found->all()), $this->actorUserId());
            $approved = $result['approved'];
            $skipped = array_values([...$skipped, ...$result['skipped']]);
        }

        return response()->json(['data' => (new RegistrationBulkApprovalData($approved, $skipped))->toArray()]);
    }

    #[Endpoint(
        summary: 'Verify, refuse or waive one entry-condition declaration of a registration',
        errors: ['validation_failed'],
        request: DecideEntryConditionData::class,
    )]
    #[Returns(data: EntryConditionAssertionData::class)]
    public function decide(Request $request, string $registration, string $entryCondition, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->registration($request, $dispatcher, $registration);
        abort_unless(Str::isUlid($entryCondition), 404);
        /** @var EntryCondition $condition */
        $condition = $dispatcher->query(RegistrationEntryConditionsQuery::class, $model)->whereKey($entryCondition)->firstOrFail();
        $data = DecideEntryConditionData::validateAndCreate($request->all());

        try {
            /** @var EntryConditionAssertion $assertion */
            $assertion = $dispatcher->dispatch(
                DecideEntryConditionAssertion::class,
                registration: $model,
                condition: $condition,
                state: $data->state,
                decidedByUserId: $this->actorUserId(),
                reasonCode: $data->reasonCode,
            );
        } catch (ModelNotFoundException|AuthorizationDenied $e) {
            throw $e;
        } catch (RuntimeException $e) {
            // A domain refusal (a decision that is not one, a condition never declared that is not waived): 422 as in the console.
            throw ValidationException::withMessages(['state' => $e->getMessage()]);
        }

        return response()->json(['data' => EntryConditionAssertionData::ofAssertion(
            $assertion,
            $condition,
            stillRequired: $condition->getAttribute('demand_position') !== null,
        )->toArray()]);
    }

    /**
     * Through `RegistrationsQuery` (`view-registrations`) inside the path's
     * brand: a malformed id and another brand's row are a 404, a token
     * without the capability a 403.
     */
    private function registration(Request $request, ActionDispatcher $dispatcher, string $key): Registration
    {
        abort_unless(Str::isUlid($key), 404);

        return $dispatcher->query(RegistrationsQuery::class, [$this->brandId($request)])->whereKey($key)->firstOrFail();
    }

    private function brandId(Request $request): string
    {
        return (string) $request->attributes->get('brand')->getKey();
    }
}
