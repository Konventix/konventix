<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Imports\BatchRunner;
use Konventix\Registration\Actions\DeleteUnusedRegistrationType;
use Konventix\Registration\Actions\Imports\ImportRegistrationType;
use Konventix\Registration\Actions\UpdateRegistrationType;
use Konventix\Registration\Data\Imports\ImportRegistrationTypeData;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Queries\RegistrationTypesQuery;

final class RegistrationTypeController
{
    public function index(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $summary = $this->event($event);
        $page = $dispatcher->query(RegistrationTypesQuery::class, $summary->event_id)
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (RegistrationType $type): array => self::map($type));
    }

    public function update(Request $request, string $type, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $dispatcher->dispatch(
            UpdateRegistrationType::class, $this->type($type), RegistrationTypeData::validateAndCreate($request->all()),
        );

        return response()->json(['data' => self::map($model)]);
    }

    public function destroy(string $type, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->dispatch(DeleteUnusedRegistrationType::class, $this->type($type));

        return response()->noContent();
    }

    public function import(Request $request, string $event, BatchRunner $batches, ActionDispatcher $dispatcher): JsonResponse
    {
        $brand = $request->attributes->get('brand');
        $source = (string) $request->query('source', '');
        abort_if($source === '', 422, 'source is required');
        $summary = $this->event($event);

        return $batches->respond($batches->run(
            (array) $request->input('items', []),
            fn (array $item, int $index) => $dispatcher->dispatch(
                ImportRegistrationType::class, $brand, $summary, $source, ImportRegistrationTypeData::validateAndCreate($item), $index,
            ),
        ));
    }

    /**
     * Registration may not read Event's models (ADR-0004), so the event is
     * resolved through its own read model: a ULID is the event's id, `slug:<x>`
     * its slug. The brand scope keeps another brand's event out.
     */
    private function event(string $key): EventSummary
    {
        $query = EventSummary::query();

        $summary = match (true) {
            Str::isUlid($key) => $query->where('event_id', $key)->first(),
            str_starts_with($key, 'slug:') && strlen($key) > 5 => $query->where('slug', substr($key, 5))->first(),
            default => null,
        };

        return $summary ?? abort(404);
    }

    private function type(string $key): RegistrationType
    {
        abort_unless(Str::isUlid($key), 404);

        return RegistrationType::query()->findOrFail($key);
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(RegistrationType $type): array
    {
        return [
            'id' => $type->id,
            'reference' => $type->getAttributes()['reference'] ?? null,
            'name' => $type->name,
            'unitAmountNet' => $type->price_declaration?->unitAmountNet,
            'taxClass' => $type->price_declaration?->taxClass->value,
            'settlement' => $type->settlement->value,
            'visibility' => $type->visibility->value,
            'grants' => array_values($type->grants->toArray()),
            'quotaIds' => array_values($type->quotas->pluck('id')->all()),
        ];
    }
}
