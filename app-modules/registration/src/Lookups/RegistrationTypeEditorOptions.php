<?php

declare(strict_types=1);

namespace Konventix\Registration\Lookups;

use Konventix\Platform\Data\PaymentMethodOptionData;
use Konventix\Platform\Pricing\PaymentMethodCatalogue;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\EntryConditionAssertion;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * What the registration-type editor offers beside the type itself (ADR-0005,
 * ADR-0066 §9.1, D-REG-21): the option lists and counts that hang off the
 * type row `RegistrationTypeQuery` found (addendum §2.3). Not a Query: the
 * page's Query has checked the capability and pinned the row, and every read
 * here is narrowed to that row's brand. Escapes `BrandScope` (ADR-0029).
 */
final class RegistrationTypeEditorOptions
{
    /** How many registrations exist under the type — terms freeze above zero. */
    public function registrationCount(RegistrationType $type): int
    {
        return Registration::withoutBrandScope()
            ->where('registration_type_id', $type->getKey())
            ->count();
    }

    /**
     * The payment methods the type may enable (ADR-0091 point 5): the
     * brand's connectable providers with whether each is offered now, plus
     * invoice — from Platform's `PaymentMethodCatalogue`, which Commerce
     * binds, so this module reads no Commerce table (ADR-0004).
     *
     * @return list<PaymentMethodOptionData>
     */
    public function paymentMethods(RegistrationType $type): array
    {
        return app(PaymentMethodCatalogue::class)->forBrand($type->brand_id);
    }

    /**
     * @return list<array{id: string, name: string, capacity: int, consumed: int}>
     */
    public function quotas(string $brandId): array
    {
        return array_values(Quota::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->orderBy('name')
            ->get()
            ->map(fn (Quota $quota): array => [
                'id' => (string) $quota->getKey(),
                'name' => $quota->name,
                'capacity' => $quota->capacity,
                'consumed' => $quota->consumed,
            ])
            ->all());
    }

    /**
     * The conditions this type may demand: the brand's live catalogue, plus
     * any archived condition the type already holds (spec §4.2) — hiding the
     * latter would let a save silently drop a condition the type is still
     * asking for. `assertionText` rides along because the card shows it
     * inline: an operator picking "Student ticket" is picking a sentence
     * somebody will be asked to tick.
     *
     * @return list<array{id: string, key: string, name: string, assertionText: string, verification: string, archived: bool}>
     */
    public function entryConditions(RegistrationType $type): array
    {
        $held = $type->entryConditions->pluck('id')->all();

        return array_values(EntryCondition::withoutBrandScope()
            ->where('brand_id', $type->brand_id)
            ->where(fn ($query) => $query->whereNull('archived_at')->orWhereIn('id', $held))
            ->orderBy('name')
            ->get()
            ->map(fn (EntryCondition $condition): array => [
                'id' => (string) $condition->getKey(),
                'key' => $condition->key,
                'name' => $condition->name,
                'assertionText' => $condition->assertion_text,
                'verification' => $condition->verification->value,
                'archived' => $condition->isArchived(),
            ])
            ->all());
    }

    /**
     * How many assertions each of this type's registrations left behind, per
     * condition — the number the card names before a removal (spec §4.2).
     * Removing a condition keeps every one of them.
     *
     * @return array<string, int>
     */
    public function assertionCounts(RegistrationType $type): array
    {
        return EntryConditionAssertion::withoutBrandScope()
            ->whereIn('registration_id', Registration::withoutBrandScope()
                ->where('registration_type_id', $type->getKey())
                ->select('id'))
            ->selectRaw('entry_condition_id, count(*) as aggregate')
            ->groupBy('entry_condition_id')
            ->pluck('aggregate', 'entry_condition_id')
            ->map(fn ($count): int => (int) $count)
            ->all();
    }

    /**
     * The sibling types of the same event this one may offer instead
     * (D-REG-21) — never itself, and never across events.
     *
     * @return list<array{id: string, name: string}>
     */
    public function alternativeTypes(RegistrationType $type): array
    {
        return array_values(RegistrationType::withoutBrandScope()
            ->where('brand_id', $type->brand_id)
            ->where('event_id', $type->event_id)
            ->whereKeyNot($type->getKey())
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (RegistrationType $sibling): array => [
                'id' => (string) $sibling->getKey(),
                'name' => $sibling->name,
            ])
            ->all());
    }
}
