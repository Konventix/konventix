<?php

declare(strict_types=1);

namespace Konventix\Competition\Rooms;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Platform\Slots\SlotRegistry;

/**
 * The chat on the competition and match pages (spec A6). Competition
 * declares the two slots and decides who sees them — the room's readers,
 * by its own room rule; whoever contributes to them (Community's room
 * panel) is the registry's business, gated per brand (ADR-0003). For
 * everybody else the slot answers nothing, so the tab and the panel do not
 * exist. The context carries what the panel needs and nothing personal:
 * the kind, the subject and the side names the page shows anyway.
 */
final class ChatSlots
{
    public const string COMPETITION_SLOT = 'competition.page.chat';

    public const string MATCH_SLOT = 'competition.match.chat';

    /**
     * @return list<array{module: string, component: string, props: array<string, mixed>}>
     */
    public function forCompetition(Competition $competition, ?Authenticatable $viewer): array
    {
        $type = new CompetitionRoomSubject;

        if ($viewer === null || ! $type->exists($competition->id) || ! $type->canRead($viewer, $competition->id)) {
            return [];
        }

        return $this->entries(self::COMPETITION_SLOT, ['kind' => 'competition', 'subjectId' => $competition->id, 'sideNames' => []]);
    }

    /**
     * @return list<array{module: string, component: string, props: array<string, mixed>}>
     */
    public function forMatch(CompetitionMatch $match, ?Authenticatable $viewer): array
    {
        $type = new MatchRoomSubject;

        if ($viewer === null || ! $type->exists($match->id) || ! $type->canRead($viewer, $match->id)) {
            return [];
        }

        return $this->entries(self::MATCH_SLOT, ['kind' => 'match', 'subjectId' => $match->id, 'sideNames' => $type->sideNames($match)]);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array{module: string, component: string, props: array<string, mixed>}>
     */
    private function entries(string $slot, array $context): array
    {
        /** @var list<array{module: string, component: string, props: array<string, mixed>}> */
        return array_values(app(SlotRegistry::class)->for($slot, $context)
            ->map(fn (array $entry): array => [
                'module' => $entry['module'],
                'component' => $entry['component'],
                'props' => $entry['props'],
            ])
            ->all());
    }
}
