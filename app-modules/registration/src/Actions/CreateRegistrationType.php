<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Registration\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Registration\Actions\Concerns\GuardsTypeConfiguration;
use Konventix\Registration\Actions\Concerns\SyncsTypeEntryConditions;
use Konventix\Registration\Actions\Concerns\SyncsTypeQuotas;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Events\RegistrationActionRecorded;
use Konventix\Registration\Models\RegistrationType;

/**
 * Creates the offer (ADR-0005). The axis combination is guarded here rather
 * than in the form, so a type created from tinker or a seeder is refused on
 * exactly the same grounds as one saved from the console.
 *
 * `brand_id` is passed in and force-filled: the operator console creates
 * types for a brand it is not resolved into (ADR-0029).
 */
final class CreateRegistrationType implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use GuardsTypeConfiguration;
    use SyncsTypeEntryConditions;
    use SyncsTypeQuotas;

    public static function capability(): BackedEnum
    {
        return Permission::ManageRegistrationTypes;
    }

    /**
     * Addendum §2.2: the brand the type is created for must be in the console scope. `ImportRegistrationType` calls `handle()` from
     * inside its own authorized Action and does not pass through here.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $brandId = $arguments['brandId'] ?? $arguments[0] ?? null;

        return is_string($brandId) && $this->mayActOnBrand($actor, $brandId);
    }

    public function handle(string $brandId, RegistrationTypeData $data): RegistrationType
    {
        $this->guardConfiguration($data);

        return DB::transaction(function () use ($brandId, $data): RegistrationType {
            $type = new RegistrationType([
                'event_id' => $data->eventId,
                'name' => $data->name,
                'visibility' => $data->visibility,
                'approval' => $data->approval,
                // ADR-0091 point 2: derived from the payment methods for a
                // paid type — exactly `[invoice]` stores `invoice`.
                'settlement' => $data->storedSettlement(),
                'confirmation_gate' => $data->confirmationGate,
                'grants' => $data->grants,
                'price_declaration' => $data->priceDeclaration,
                'terms_days' => $data->termsDays,
                // Not a frozen axis either (Task 19): the ceiling applies to
                // the next submission — the quantity an existing
                // registration bought sits on its own row and is not
                // reinterpreted by lowering it.
                'max_quantity_per_registration' => $data->maxQuantityPerRegistration,
                // Not a frozen axis (#218): closing a sale early or extending
                // it by a day is an operational decision — it reinterprets
                // nobody's existing registration the way the terms would.
                // Normalised to UTC (#237): the payload carries the
                // browser's own offset, and a zone-less column would
                // otherwise store the operator's wall-clock digits.
                'sales_start' => $data->salesStartInstant(),
                'sales_end' => $data->salesEndInstant(),
                // D-REG-21: the "buy the regular ticket instead" pointer.
                // Not an axis — it grants nothing and may be set or cleared
                // at any time.
                'alternative_registration_type_id' => $data->alternativeRegistrationTypeId,
                // ADR-0091, D-REG-32: not frozen — the list and the default
                // are snapshotted on every settlement request, so a change
                // reaches the checkouts requested after it and never a line
                // already in a cart.
                'payment_methods' => $data->storedPaymentMethods(),
                'default_payment_method' => $data->storedDefaultPaymentMethod(),
                'is_addon' => $data->isAddOn,
                // #823: the door phase. Not frozen either — it reaches the
                // bookings made after it and reinterprets no registration
                // that exists. The instant is normalised to UTC like the
                // sales window (#237).
                'door_starts_at' => $data->doorStartsAtInstant(),
                'door_fee_net' => $data->storedDoorFeeNet(),
                'door_payment_methods' => $data->storedDoorPaymentMethods(),
            ]);

            $type->forceFill(['brand_id' => $brandId])->save();

            $this->guardAlternativeType($type, $data->alternativeRegistrationTypeId, $data->eventId);
            $this->syncQuotas($type, $data->quotaIds);
            // Not a frozen axis either (D-REG-19): which declarations a type
            // asks for stays editable after it has sold, because the
            // evidence is each assertion's own snapshot.
            $this->syncEntryConditions($type, $data->entryConditionIds);

            AfterCommit::dispatch(new RegistrationActionRecorded('registration.type-created', (string) $type->getKey(), $brandId, ['name' => $type->name, 'event_id' => $type->event_id]));

            return $type->refresh();
        });
    }
}
