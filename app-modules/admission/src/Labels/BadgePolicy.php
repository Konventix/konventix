<?php

declare(strict_types=1);

namespace Konventix\Admission\Labels;

use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeRule;
use Konventix\Admission\Models\RegistrationSummary;

/**
 * The one place that answers "does this ticket get a badge label?" and "which
 * label fields may the visitor choose?" (#759, D-BDG-16, D-BDG-19, D-BDG-20).
 * It is asked at every use, never stored per ticket, so a change reaches
 * tickets already sold and jobs already waiting (D-BDG-19).
 *
 * Label, most specific first, the first level that says yes or no wins:
 * a ticket type of the event; for crew the crew of the event; the event; for
 * crew the crew of the brand; the brand. Crew is an admission without a
 * registration (D-STF-01). **When no level says anything, the answer is yes**:
 * that is what happened before the rules existed, so an instance where nobody
 * configured them behaves as before (wave rule 2026-11-09; this deliberately
 * departs from D-BDG-17, "without settings everything is off", until the
 * operator sets `admission.badges.without_rules` to `off`). Once the
 * operator saves the brand's rules, the brand level says yes or no.
 *
 * Fields: the event's table, else the brand's, else today's defaults
 * (`BadgeFieldConfig::legacy()`). There is no ticket type level for fields.
 */
final class BadgePolicy
{
    public function labelFor(Admission $admission): bool
    {
        return $this->labelDecision($admission)['enabled'];
    }

    /**
     * @return array{enabled: bool, source: string}
     */
    public function labelDecision(Admission $admission): array
    {
        $crew = $admission->registration_id === null;
        $typeId = $crew ? null : RegistrationSummary::withoutBrandScope()
            ->where('brand_id', $admission->brand_id)
            ->where('registration_id', $admission->registration_id)
            ->value('registration_type_id');

        return $this->labelFrom($admission->brand_id, $admission->event_id, $crew, is_string($typeId) ? $typeId : null);
    }

    /**
     * @return array{enabled: bool, source: string}
     */
    public function labelFrom(string $brandId, string $eventId, bool $crew, ?string $typeId): array
    {
        $rules = $this->rulesOf($brandId, $eventId);
        $chain = $crew
            ? [
                [BadgeRule::EVENT_CREW, BadgeRule::keyFor(BadgeRule::EVENT_CREW, $eventId)],
                [BadgeRule::EVENT, BadgeRule::keyFor(BadgeRule::EVENT, $eventId)],
                [BadgeRule::CREW, BadgeRule::keyFor(BadgeRule::CREW)],
                [BadgeRule::BRAND, BadgeRule::keyFor(BadgeRule::BRAND)],
            ]
            : [
                [BadgeRule::TYPE, $typeId === null ? '' : BadgeRule::keyFor(BadgeRule::TYPE, $eventId, $typeId)],
                [BadgeRule::EVENT, BadgeRule::keyFor(BadgeRule::EVENT, $eventId)],
                [BadgeRule::BRAND, BadgeRule::keyFor(BadgeRule::BRAND)],
            ];

        foreach ($chain as [$source, $key]) {
            $enabled = ($rules[$key] ?? null)?->label_enabled;

            if ($enabled !== null) {
                return ['enabled' => $enabled, 'source' => $source];
            }
        }

        // Nothing set at any level: `admission.badges.without_rules` decides
        // (`today`, the default, as before the rules; `off`, D-BDG-17).
        return ['enabled' => config('admission.badges.without_rules') !== 'off', 'source' => 'default'];
    }

    public function fieldConfig(string $brandId, string $eventId): BadgeFieldConfig
    {
        $rules = $this->rulesOf($brandId, $eventId);

        foreach ([BadgeRule::keyFor(BadgeRule::EVENT, $eventId), BadgeRule::keyFor(BadgeRule::BRAND)] as $key) {
            $fields = ($rules[$key] ?? null)?->fields;

            if ($fields !== null) {
                return BadgeFieldConfig::fromArray($fields);
            }
        }

        return BadgeFieldConfig::legacy();
    }

    /**
     * @return array<string, BadgeRule>
     */
    private function rulesOf(string $brandId, string $eventId): array
    {
        // Read at every question and kept nowhere: a changed rule must reach
        // a long-lived worker at once (D-BDG-19).
        return BadgeRule::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where(fn ($query) => $query->whereNull('event_id')->orWhere('event_id', $eventId))
            ->get()
            ->keyBy('rule_key')
            ->all();
    }
}
