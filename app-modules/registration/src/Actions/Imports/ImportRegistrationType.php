<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions\Imports;

use BackedEnum;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Imports\BatchItemResult;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Actions\CreateRegistrationType;
use Konventix\Registration\Data\Imports\ImportRegistrationTypeData;
use Konventix\Registration\Data\PriceDeclarationData;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Enums\PriceDisplay;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\RegistrationType;

/**
 * One external offer, created through `CreateRegistrationType` so the axis
 * and seating-grant guards apply exactly as in the console. Idempotent on the
 * source's reference.
 *
 * DryRunSafe: only rows are written (no entry conditions, so no event).
 */
final class ImportRegistrationType implements AuthorizingAction, DryRunSafe
{
    public const string ENTITY = 'registration.type';

    /** The import's payment terms; settlement `external` never uses them. */
    private const int TERMS_DAYS = 14;

    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    public function handle(Brand $brand, EventSummary $event, string $source, ImportRegistrationTypeData $data, int $index): BatchItemResult
    {
        $claim = app(ExternalReferences::class)->claim(
            $source, self::ENTITY, $data->reference, (string) $brand->getKey(),
            fn (): string => $this->create($brand, $event, $data),
        );

        return $claim->created
            ? BatchItemResult::created($index, $claim->id, $data->reference)
            : BatchItemResult::existing($index, $claim->id, $data->reference);
    }

    private function create(Brand $brand, EventSummary $event, ImportRegistrationTypeData $data): string
    {
        $taken = RegistrationType::query()
            ->where('event_id', $event->event_id)
            ->where('name', $data->name)
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => "The event already has a type named {$data->name} without this reference."]);
        }

        $type = app(CreateRegistrationType::class)->handle((string) $brand->getKey(), new RegistrationTypeData(
            eventId: $event->event_id,
            name: $data->name,
            visibility: $data->visibility,
            approval: $data->approval,
            settlement: $data->settlement,
            confirmationGate: $data->confirmationGate,
            termsDays: self::TERMS_DAYS,
            maxQuantityPerRegistration: $data->maxQuantityPerRegistration,
            grants: $data->grants,
            priceDeclaration: new PriceDeclarationData(
                unitAmountNet: $data->unitAmountNet,
                taxClass: $data->taxClass,
                display: PriceDisplay::Gross,
            ),
            quotaIds: [],
            salesStart: $data->salesStart,
            salesEnd: $data->salesEnd,
        ));

        return (string) $type->getKey();
    }
}
