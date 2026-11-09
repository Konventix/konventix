<?php

declare(strict_types=1);

namespace Konventix\Admission\Doors;

use Konventix\Admission\Labels\BadgePolicy;
use Konventix\Admission\Labels\BadgeRuleBook;
use Konventix\Admission\Models\BadgeRule;

/**
 * What the guest gets at the door, resolved for the whole event (#759,
 * D-BDG-24): per ticket type, for crew and for a type the table does not list,
 * as `badge_handouts` in the entrance feed. A table, not a row per ticket, so a
 * changed rule reaches the door with the next poll without writing an entry for
 * every ticket (D-BDG-19). No personal data: ticket type ids and names, as the
 * door already holds them (ADR-0033).
 *
 * Null while the brand has no badge rule at all: the door then shows nothing,
 * which is what it did before the rules existed.
 */
final class BadgeHandoutTable
{
    public function __construct(
        private readonly BadgePolicy $policy,
        private readonly BadgeRuleBook $book,
    ) {}

    /**
     * @return array{types: list<array{id: string, name: string, label: bool, a6: string}>, crew: array{label: bool, a6: string}, default: array{label: bool, a6: string}}|null
     */
    public function for(string $brandId, string $eventId): ?array
    {
        if (! BadgeRule::withoutBrandScope()->where('brand_id', $brandId)->exists()) {
            return null;
        }

        $types = [];

        foreach ($this->book->typesOfEvent($brandId, $eventId) as $typeId => $name) {
            $types[] = ['id' => (string) $typeId, 'name' => $name] + $this->handout($brandId, $eventId, false, $typeId);
        }

        return [
            'types' => $types,
            'crew' => $this->handout($brandId, $eventId, true, null),
            'default' => $this->handout($brandId, $eventId, false, null),
        ];
    }

    /**
     * @return array{label: bool, a6: string}
     */
    private function handout(string $brandId, string $eventId, bool $crew, ?string $typeId): array
    {
        $handout = $this->policy->handoutFrom($brandId, $eventId, $crew, $typeId);

        return ['label' => $handout['label'], 'a6' => $handout['a6']];
    }
}
