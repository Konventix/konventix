<?php

declare(strict_types=1);

namespace Konventix\Admission\Labels;

use Konventix\Admission\Enums\BadgeRoute;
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
    /** The routes a rule can name for the A6 (D-BDG-15). */
    public const array A6_ROUTES = ['download', 'entrance', 'batch'];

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

        foreach ($this->chain($eventId, $crew, $typeId) as [$source, $key]) {
            $enabled = ($rules[$key] ?? null)?->label_enabled;

            if ($enabled !== null) {
                return ['enabled' => $enabled, 'source' => $source];
            }
        }

        // Nothing set at any level: `admission.badges.without_rules` decides
        // (`today`, the default, as before the rules; `off`, D-BDG-17).
        return ['enabled' => config('admission.badges.without_rules') !== 'off', 'source' => 'default'];
    }

    /**
     * The A6 badge for one ticket (#759, D-BDG-14..16): whether it is handed
     * out, by which routes (download, entrance, batch; the console's single
     * print is never a rule, D-BDG-26) and from which level each came. Both
     * inherit on their own, down the same chain as the label. **Without a
     * rule the A6 is off in every mode**: it is new, nothing used to print
     * it, so an instance that never configured it keeps its door as it was.
     * `document` is the uploaded PDF: the event's, else the brand's.
     *
     * @return array{enabled: bool, routes: list<string>, source: string, routes_source: string, document: string|null}
     */
    public function a6For(Admission $admission): array
    {
        $crew = $admission->registration_id === null;
        $typeId = $crew ? null : RegistrationSummary::withoutBrandScope()
            ->where('brand_id', $admission->brand_id)
            ->where('registration_id', $admission->registration_id)
            ->value('registration_type_id');

        return $this->a6From($admission->brand_id, $admission->event_id, $crew, is_string($typeId) ? $typeId : null);
    }

    /**
     * @return array{enabled: bool, routes: list<string>, source: string, routes_source: string, document: string|null}
     */
    public function a6From(string $brandId, string $eventId, bool $crew, ?string $typeId): array
    {
        $rules = $this->rulesOf($brandId, $eventId);
        $enabled = null;
        $routes = null;
        $source = 'default';
        $routesSource = 'default';

        foreach ($this->chain($eventId, $crew, $typeId) as [$scope, $key]) {
            $rule = $rules[$key] ?? null;

            if ($enabled === null && $rule?->a6_enabled !== null) {
                $enabled = $rule->a6_enabled;
                $source = $scope;
            }

            if ($routes === null && $rule?->a6_routes !== null) {
                $routes = array_values(array_intersect(self::A6_ROUTES, $rule->a6_routes));
                $routesSource = $scope;
            }
        }

        $document = null;

        foreach ([BadgeRule::keyFor(BadgeRule::EVENT, $eventId), BadgeRule::keyFor(BadgeRule::BRAND)] as $key) {
            $document ??= isset($rules[$key]) ? $rules[$key]->a6_media_id : null;
        }

        return [
            'enabled' => $enabled ?? false,
            'routes' => $enabled === true ? ($routes ?? []) : [],
            'source' => $source,
            'routes_source' => $routesSource,
            'document' => $document,
        ];
    }

    /**
     * Whether this ticket may take the A6 the given way: the rule says yes,
     * names the route, and a PDF is there to hand out.
     */
    public function a6Allows(Admission $admission, BadgeRoute $route): bool
    {
        $a6 = $this->a6For($admission);

        return $a6['enabled'] && $a6['document'] !== null && in_array($route->value, $a6['routes'], true);
    }

    /**
     * What a ticket gets at the entrance, in one answer for the ticket page and
     * the door display (#759, D-BDG-24): whether a label, and the A6 as
     * `printer` (printed by the entrance printer), `batch` (taken from the
     * console's batch), `download` (the visitor prints it) or `none`. With
     * more than one route the one nearest the door wins. An A6 without an
     * uploaded PDF is `none`. `configured` is false while no rule says anything
     * about this ticket: a display then stays away, so an instance that never
     * set the rules shows nothing new.
     *
     * @return array{label: bool, a6: 'printer'|'batch'|'download'|'none', configured: bool}
     */
    public function handoutFrom(string $brandId, string $eventId, bool $crew, ?string $typeId): array
    {
        $a6 = $this->a6From($brandId, $eventId, $crew, $typeId);
        $routes = $a6['document'] === null ? [] : $a6['routes'];

        $label = $this->labelFrom($brandId, $eventId, $crew, $typeId);

        return [
            'configured' => $label['source'] !== 'default' || $a6['source'] !== 'default',
            'label' => $label['enabled'],
            'a6' => match (true) {
                in_array('entrance', $routes, true) => 'printer',
                in_array('batch', $routes, true) => 'batch',
                in_array('download', $routes, true) => 'download',
                default => 'none',
            },
        ];
    }

    /**
     * @return array{label: bool, a6: 'printer'|'batch'|'download'|'none', configured: bool}
     */
    public function handoutFor(Admission $admission): array
    {
        $crew = $admission->registration_id === null;
        $typeId = $crew ? null : RegistrationSummary::withoutBrandScope()
            ->where('brand_id', $admission->brand_id)
            ->where('registration_id', $admission->registration_id)
            ->value('registration_type_id');

        return $this->handoutFrom($admission->brand_id, $admission->event_id, $crew, is_string($typeId) ? $typeId : null);
    }

    /**
     * The levels a ticket answers to, most specific first: for a ticket type
     * of an event, the event, the brand; for crew the crew of the event, the
     * event, the crew of the brand, the brand.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function chain(string $eventId, bool $crew, ?string $typeId): array
    {
        return $crew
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
