<?php

declare(strict_types=1);

namespace Konventix\Admission\Labels;

use Konventix\Admission\Data\A6RuleData;
use Konventix\Admission\Data\EventBadgeRulesData;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeRule;
use Konventix\Admission\Models\RegistrationSummary;
use Konventix\Platform\Sales\EventTicketTypes;

/**
 * The rules as a console shows them (#759): what the brand says, what an event
 * overrides, and for each ticket type of the event, and for crew, what finally
 * applies and from which level. The event's ticket types come from Registration
 * through Platform's `Sales\EventTicketTypes` (ADR-0004), sold or not; the
 * registrations Admission has been told about add any type the contract did
 * not name.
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

        // Every type of the event from Registration through Platform's contract
        // (#759); what Admission has seen of tickets fills in where nothing is
        // bound, and a type nobody bought yet is no longer missing.
        $types = app(EventTicketTypes::class)->forEvent($brandId, $eventId);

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
     * @return list<array{key: string, name: string|null, crew: bool, enabled: bool, source: string, a6: bool, a6Routes: list<string>, a6Source: string}>
     */
    public function overview(string $brandId, string $eventId): array
    {
        $rows = [];

        foreach ($this->typesOfEvent($brandId, $eventId) as $typeId => $name) {
            $rows[] = ['key' => $typeId, 'name' => $name, 'crew' => false] + $this->policy->labelFrom($brandId, $eventId, false, $typeId) + $this->a6Summary($brandId, $eventId, false, $typeId);
        }

        $rows[] = ['key' => 'crew', 'name' => null, 'crew' => true] + $this->policy->labelFrom($brandId, $eventId, true, null) + $this->a6Summary($brandId, $eventId, true, null);

        return $rows;
    }

    /**
     * Whether the rules give no ticket of the event a label: every ticket type
     * and crew resolve to "no label" (#759, D-BDG-17). The label stations page
     * warns about it, because a station then prints nothing at check-in.
     */
    public function printsNoLabel(string $brandId, string $eventId): bool
    {
        foreach ($this->overview($brandId, $eventId) as $row) {
            if ($row['enabled']) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{a6: bool, a6Routes: list<string>, a6Source: string}
     */
    private function a6Summary(string $brandId, string $eventId, bool $crew, ?string $typeId): array
    {
        $a6 = $this->policy->a6From($brandId, $eventId, $crew, $typeId);

        return ['a6' => $a6['enabled'], 'a6Routes' => $a6['routes'], 'a6Source' => $a6['source']];
    }

    /**
     * Where the A6 PDF of an event comes from: its own, the brand's, or none.
     *
     * @return array{source: 'event'|'brand'|null}
     */
    public function documentOf(string $brandId, string $eventId): array
    {
        $a6 = $this->policy->a6From($brandId, $eventId, false, null)['document'];

        if ($a6 === null) {
            return ['source' => null];
        }

        return ['source' => $this->rule($brandId, BadgeRule::keyFor(BadgeRule::EVENT, $eventId))?->a6_media_id === $a6 ? 'event' : 'brand'];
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
        $typesA6 = [];

        foreach (array_keys($this->typesOfEvent($brandId, $eventId)) as $typeId) {
            $typeRule = $this->rule($brandId, BadgeRule::keyFor(BadgeRule::TYPE, $eventId, $typeId));
            $types[$typeId] = $typeRule?->label_enabled;
            $typesA6[$typeId] = A6RuleData::ofRule($typeRule);
        }

        return [
            'rules' => new EventBadgeRulesData(
                labelEnabled: $event?->label_enabled,
                crewLabel: $this->rule($brandId, BadgeRule::keyFor(BadgeRule::EVENT_CREW, $eventId))?->label_enabled,
                types: $types,
                fields: $event?->fields,
                a6: A6RuleData::ofRule($event),
                crewA6: A6RuleData::ofRule($this->rule($brandId, BadgeRule::keyFor(BadgeRule::EVENT_CREW, $eventId))),
                typesA6: $typesA6,
                hasDocument: $event?->a6_media_id !== null,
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
