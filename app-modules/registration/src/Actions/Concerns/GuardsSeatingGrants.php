<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions\Concerns;

use Illuminate\Validation\ValidationException;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\SeatingMode;

/**
 * The cross-grant rules of a seating grant (seating design §7.1), shared by
 * `GuardsTypeConfiguration` (type create/update) and `AmendRegistration`
 * (a delta that adds a seating grant).
 *
 * - A seating grant names at least one category and a mode; without either
 *   the picker has nothing to offer and Resources could not build a claim.
 * - One seating grant per grant list. Resources keys its claims on
 *   `(registration_id, amendment_id)` — one per confirmation occasion — so
 *   a second grant would be silently dropped. Several categories are one
 *   grant with several `resourceTypeIds`.
 * - A category is either claimed first-fit (`resource_claim`) or offered for
 *   picking (`seating`), never both on the same type: the first-fit booking
 *   would take the very places the registrant is then asked to choose from.
 *
 * `guardRowGrant()` adds the rules of a row grant (#611, ADR-0090, row
 * tickets design §5.2), which need the whole type and so run only at type
 * create and update. Each refusal names the field the organiser fixes —
 * `grants.N.rowSeatsMin` and its siblings, `maxQuantityPerRegistration`,
 * `settlement` — so the editor shows it there (ADR-0055).
 */
trait GuardsSeatingGrants
{
    /**
     * @param  list<GrantData>  $grants
     */
    private function guardSeatingGrants(array $grants): void
    {
        foreach ($grants as $index => $grant) {
            if ($grant->kind !== GrantKind::Seating && ($grant->rowSeatsMin !== null || $grant->rowSeatsMax !== null)) {
                throw ValidationException::withMessages([
                    "grants.{$index}.rowSeatsMin" => __('Only a seating grant can book a row.'),
                ]);
            }
        }

        $seating = array_values(array_filter(
            $grants,
            fn (GrantData $grant): bool => $grant->kind === GrantKind::Seating,
        ));

        if ($seating === []) {
            return;
        }

        if (count($seating) > 1) {
            throw ValidationException::withMessages([
                'grants' => __('A type carries at most one seating grant; list every category it may choose from in that grant.'),
            ]);
        }

        $grant = $seating[0];

        if ($grant->resourceTypeIds === null || $grant->resourceTypeIds === [] || $grant->seatingMode === null) {
            throw ValidationException::withMessages([
                'grants' => __('A seating grant needs at least one category and a seating mode.'),
            ]);
        }

        foreach ($grants as $other) {
            if (
                $other->kind === GrantKind::ResourceClaim
                && $other->resourceTypeId !== null
                && in_array($other->resourceTypeId, $grant->resourceTypeIds, true)
            ) {
                throw ValidationException::withMessages([
                    'grants' => __('Category :id is both claimed first-fit and offered for seating; a category is one or the other.', [
                        'id' => $other->resourceTypeId,
                    ]),
                ]);
            }
        }
    }

    /**
     * A row grant (D-REG-27, D-REG-29, D-REG-31): `2 <= rowSeatsMin <=
     * rowSeatsMax`; `rowSeatsMin` at least the type's admissions (six people
     * need six seats), and at least one admission; holders pick their seats
     * (`pick`, D-RES-12); the grant's quantity is one row and the type sells
     * one per registration (`max_quantity_per_registration` null — two rows
     * are two purchases); any settlement but `external`, judged as stored
     * (`storedSettlement()`, ADR-0091): a paid type with any list of payment
     * methods passes, invoice-only (`invoice`) and every other list
     * (`instant`) alike. Approval is allowed:
     * the row grant is a switch on an ordinary type, not a type of its own.
     * Every refusal collects at once, so the organiser sees all of them.
     *
     * @param  list<GrantData>  $grants
     */
    private function guardRowGrant(array $grants, RegistrationTypeData $data): void
    {
        $index = null;

        foreach ($grants as $position => $grant) {
            if ($grant->isRowGrant()) {
                $index = $position;

                break;
            }
        }

        if ($index === null) {
            return;
        }

        $grant = $grants[$index];
        $field = "grants.{$index}";
        $errors = [];

        $admissions = 0;

        foreach ($grants as $other) {
            if ($other->kind === GrantKind::Admission) {
                $admissions += $other->quantity;
            }
        }

        $min = $grant->rowSeatsMin;
        $max = $grant->rowSeatsMax;

        if ($min === null) {
            $errors["{$field}.rowSeatsMin"] = __('Set both the smallest and the largest row size.');
        } elseif ($min < 2) {
            $errors["{$field}.rowSeatsMin"] = __('A row needs at least two seats.');
        } elseif ($admissions > 0 && $min < $admissions) {
            $errors["{$field}.rowSeatsMin"] = trans_choice(
                '{1} :count person needs a row of at least :count seat.|[2,*] :count people need a row of at least :count seats.',
                $admissions,
                ['count' => $admissions],
            );
        }

        if ($max === null) {
            $errors["{$field}.rowSeatsMax"] = __('Set both the smallest and the largest row size.');
        } elseif ($min !== null && $max < $min) {
            $errors["{$field}.rowSeatsMax"] = __('The largest row cannot be smaller than the smallest.');
        }

        if ($admissions === 0) {
            $errors['grants'] = __('A row ticket needs an admission grant — the people the row seats.');
        }

        if ($grant->seatingMode !== SeatingMode::Pick) {
            $errors["{$field}.seatingMode"] = __('In a row ticket the holders pick their own seats — choose pick.');
        }

        if ($grant->quantity !== 1) {
            $errors["{$field}.quantity"] = __('A row ticket books one row: set the quantity to 1.');
        }

        if ($data->maxQuantityPerRegistration !== null) {
            $errors['maxQuantityPerRegistration'] = __('A row ticket is one row per registration — leave this empty; two rows are two purchases.');
        }

        if ($data->storedSettlement() === RegistrationSettlement::External) {
            $errors['settlement'] = __('A row ticket cannot be settled externally.');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
