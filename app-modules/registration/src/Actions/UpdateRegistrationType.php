<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Registration\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Registration\Actions\Concerns\GuardsTypeConfiguration;
use Konventix\Registration\Actions\Concerns\SyncsTypeEntryConditions;
use Konventix\Registration\Actions\Concerns\SyncsTypeQuotas;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Events\RegistrationActionRecorded;
use Konventix\Registration\Models\RegistrationType;

/**
 * Edits an offer.
 *
 * Once registrations exist against the type, its terms freeze: event,
 * approval, settlement, gate, payment terms, grants and price may no longer
 * change, and only the name, the visibility and the quota links stay
 * editable. That is not caution — the Actions read the type's *current* axes
 * when a payment lands or an approval is given, so editing them under live
 * registrations reinterprets those registrations rather than migrating them.
 * A different offer is a new type; the SPEC says the same about amendments
 * ("a type change re-opens settlement, approval and gate at once").
 *
 * The payment methods and their default stay editable too (ADR-0091,
 * D-REG-32): they are snapshotted on each settlement request, so a change
 * reinterprets nobody. Only a change that would move the derived settlement
 * between "invoice only" and a cart type is refused, as a settlement change.
 */
final class UpdateRegistrationType implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use GuardsTypeConfiguration;
    use SyncsTypeEntryConditions;
    use SyncsTypeQuotas;

    public static function capability(): BackedEnum
    {
        return Permission::ManageRegistrationTypes;
    }

    /** Addendum §2.2: the type's brand must be in the console scope. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(RegistrationType $type, RegistrationTypeData $data): RegistrationType
    {
        $this->guardConfiguration($data);
        $this->guardFrozenAxes($type, $data);
        $this->guardAlternativeType($type, $data->alternativeRegistrationTypeId, $data->eventId);

        return DB::transaction(function () use ($type, $data): RegistrationType {
            $type->forceFill([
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
                // at any time, live type or not.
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
            ])->save();

            $this->syncQuotas($type, $data->quotaIds);
            // Deliberately outside `frozenAxes()` (D-REG-19): a sold type
            // still accepts a new condition. Nothing retroactive follows —
            // the registrations that exist write no assertion and show as
            // *not asserted*, and a removed condition leaves its historic
            // rows standing.
            $this->syncEntryConditions($type, $data->entryConditionIds);

            AfterCommit::dispatch(new RegistrationActionRecorded('registration.type-updated', (string) $type->getKey(), $type->brand_id, ['name' => $type->name, 'event_id' => $type->event_id]));

            // The quotas it now draws on ride along (addendum §2.3), escaped
            // per relation: `refresh()` reloads relations through the brand
            // scope, which reads nothing on the admin host.
            return $type->refresh()->load([
                'quotas' => fn ($query) => $query->withoutGlobalScope(BrandScope::class),
            ]);
        });
    }
}
