<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Imports\BatchRunner;
use Konventix\Registration\Actions\Imports\ImportRegistration;
use Konventix\Registration\Data\Imports\ImportRegistrationData;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Queries\ImportedRegistrationsQuery;
use Throwable;

final class RegistrationImportController
{
    #[Endpoint(summary: 'Import registrations, one result per item', errors: ['validation_failed', 'http_422'], request: ImportRegistrationData::class, items: true, query: ['source' => 'string!'])]
    #[Returns(batch: true)]
    public function store(Request $request, BatchRunner $batches, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        $source = $this->source($request);

        return $batches->respond($batches->run(
            (array) $request->input('items', []),
            fn (array $item, int $index) => $dispatcher->dispatch(
                ImportRegistration::class, $brand, $source, ImportRegistrationData::validateAndCreate($item), $index,
            ),
            // An unparseable time is the item's own validation failure, not a crash.
            function (array $item): ?CarbonImmutable {
                try {
                    $at = isset($item['at']) ? (string) $item['at'] : '';
                    $parsed = preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $at) === 1 ? CarbonImmutable::parse($at) : null;

                    // A zone-less or future time runs on the real clock and fails validation there.
                    return $parsed !== null && $parsed->lessThanOrEqualTo(now()->addMinutes(5)) ? $parsed : null;
                } catch (Throwable) {
                    return null;
                }
            },
        ));
    }

    #[Endpoint(summary: 'List the registrations imported from a source', errors: ['http_422'], query: ['source' => 'string!'])]
    #[Returns(list: true, shape: ['reference' => '?string', 'id' => 'string', 'registrationTypeId' => 'string', 'registrantUserId' => 'string', 'status' => 'string', 'paymentStatus' => 'string'])]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        $page = $dispatcher->query(ImportedRegistrationsQuery::class, $this->source($request), (string) $brand->getKey())
            ->cursorPaginate(max(1, min((int) $request->query('limit', 200), 200)));

        return ListEnvelope::from($page, fn (Registration $registration): array => [
            'reference' => $registration->getAttribute('reference'),
            'id' => $registration->id,
            'registrationTypeId' => $registration->registration_type_id,
            'registrantUserId' => $registration->registrant_user_id,
            'status' => $registration->status->value,
            'paymentStatus' => $registration->payment_status->value,
        ]);
    }

    private function source(Request $request): string
    {
        $source = (string) $request->query('source', '');
        abort_if($source === '', 422, 'source is required');

        return $source;
    }
}
