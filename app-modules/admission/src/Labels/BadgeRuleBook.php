<?php

declare(strict_types=1);

namespace Konventix\Admission\Labels;

use Konventix\Admission\Data\EventBadgeRulesData;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeRule;
use Konventix\Admission\Models\RegistrationSummary;

/**
 * The rules as a console shows them (#759): what the brand says, what an event
 * overrides, and for each ticket type of the event, and for crew, what finally
 * applies and from which level. Admission knows an event's ticket types only
 * from the registrations it has been told about (ADR-0004), so a type nobody
 * has bought yet is not listed; a later Platform contract with Registration's
 * catalogue closes that.
 */
final class BadgeRuleBook
{
    public function __construct(private readonly BadgePolicy $policy) {}

    /**
     * @return array<string, string> type id => name, by name
     */
    public function typesOfEvent(string $brandId, string $eventId): array
    {
        $registrationIds = Admission::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereNotNull('registration_id')
            ->select('registration_id');

        $types = [];

        RegistrationSummary::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('registration_id', $registrationIds)
            ->whereNotNull('registration_type_id')
            ->get(['registration_type_id', 'type_name'])
            ->each(function (RegistrationSummary $summary) use (&$types): void {
                $types[(string) $summary->registration_type_id] ??= (string) ($summary->type_name ?? $summary->registration_type_id);
            });

        asort($types);

        return $types;
    }

    /**
     * What applies per ticket type and for crew.
     *
     * @return list<array{key: string, name: string|null, crew: bool, enabled: bool, source: string}>
     */
    public function overview(string $brandId, string $eventId): array
    {
        $rows = [];

        foreach ($this->typesOfEvent($brandId, $eventId) as $typeId => $name) {
            $rows[] = ['key' => $typeId, 'name' => $name, 'crew' => false] + $this->policy->labelFrom($brandId, $eventId, false, $typeId);
        }

        $rows[] = ['key' => 'crew', 'name' => null, 'crew' => true] + $this->policy->labelFrom($brandId, $eventId, true, null);

        return $rows;
    }

    /**
     * The event's own overrides as the form edits them, and the brand's table
     * the field editor starts from.
     *
     * @return array{rules: EventBadgeRulesData, brandConfigured: bool, brandFields: array<string, array{mode: string, default: bool}>}
     */
    public function eventForm(string $brandId, string $eventId): array
    {
        $brand = $this->rule($brandId, BadgeRule::keyFor(BadgeRule::BRAND));
        $event = $this->rule($brandId, BadgeRule::keyFor(BadgeRule::EVENT, $eventId));
        $types = [];

        foreach (array_keys($this->typesOfEvent($brandId, $eventId)) as $typeId) {
            $types[$typeId] = $this->rule($brandId, BadgeRule::keyFor(BadgeRule::TYPE, $eventId, $typeId))?->label_enabled;
        }

        return [
            'rules' => new EventBadgeRulesData(
                labelEnabled: $event?->label_enabled,
                crewLabel: $this->rule($brandId, BadgeRule::keyFor(BadgeRule::EVENT_CREW, $eventId))?->label_enabled,
                types: $types,
                fields: $event?->fields,
            ),
            'brandConfigured' => $brand !== null,
            'brandFields' => $brand?->fields === null ? BadgeFieldConfig::defaults() : BadgeFieldConfig::fromArray($brand->fields)->fields,
        ];
    }

    public function rule(string $brandId, string $key): ?BadgeRule
    {
        return BadgeRule::withoutBrandScope()->where('brand_id', $brandId)->where('rule_key', $key)->first();
    }
}
