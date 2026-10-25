<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Floor;

use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Illuminate\Support\Str;
use Konventix\Resources\Enums\StationType;
use LogicException;

/**
 * The showcase hall plan "Saalplan" (STORY.md "Demo-LAN Vorverkauf", the
 * Floor rows of the slice contract), as a `konventix.plan/v1` document ready
 * for `ImportPlanDocument`.
 *
 * The geometry is `saalplan.json`, built with the repo skill
 * `seating-plan-authoring` from `saalplan.spec.json` (its editable source:
 * `python3 .claude/skills/seating-plan-authoring/scripts/plan.py build
 * saalplan.spec.json -o saalplan.json --svg saalplan.svg`, zero errors and
 * zero warnings): the "Demo-Halle", 32 × 24 m, with a stage, eight LAN blocks
 * A–H of two back-to-back rows of ten, a "Clan-Bereich" zone around B and C,
 * a "Bar & Lounge" zone, twelve single seats S (four accessible), the four
 * places of the "Orga-Tisch", tables, pillars and signs — 176 places of the
 * one category "Sitzplatz" (a placeholder id in the file, mapped by slug on
 * import).
 *
 * What the skill's script cannot write, this class adds per import:
 *
 * - **Rows** (ADR-0090): "Reihe A1" is A-01 … A-10, "Reihe A2" A-11 … A-20,
 *   and so on to "Reihe H2" — sixteen rows of ten for the "10er Reihe" row
 *   ticket. The rows of the Clan-Bereich (B and C) are groups-only (D-RES-11),
 *   so single tickets stay out of them.
 * - **Stations** (ADR-0086): Einlass, Infopoint, Turnierleitung, Kaffeebar
 *   and Abholung, each turned towards the hall, so every one is a viewpoint
 *   of the plan view and Admission and Commerce can bind to them by name.
 * - **Fresh ids.** An id that exists under another plan is refused, so every
 *   import re-mints all of them. The Clan-Bereich zone is minted first: a row
 *   ticket's checkout takes the first fitting row ordered by the smallest
 *   zone id of its places (`FittingSeatRows`), and ULIDs minted in one run
 *   sort in minting order, so the clan rows are offered before the open hall.
 * - **The stage's variation**: on Demo-LAN Vorverkauf the island G is
 *   blocked (not yet released for sale).
 *
 * `copyOf()` is the Planung edition's "copy" of an existing plan: the same
 * document with new ids, each element's `originId` naming the element it was
 * copied from (the design's "reserved for copies"). Resources has no copy
 * Action; the import of the copied document is the closest honest thing.
 */
final class Saalplan
{
    /** The plan's name on every event (contract: "one plan per event named Saalplan"). */
    public const string NAME = 'Saalplan';

    /** The seat category every place belongs to (contract: "Sitzplatz"). */
    public const string CATEGORY_NAME = 'Sitzplatz';

    public const string CATEGORY_SLUG = 'sitzplatz';

    /** The placeholder category id in `saalplan.json` (`PlanImportCommand::PLACEHOLDER_CATEGORY`). */
    public const string PLACEHOLDER_CATEGORY = '00000000000000000000000000';

    /** The LAN blocks; each holds two rows of ten. */
    public const array BLOCKS = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];

    /** Blocks whose rows are for row tickets only (the Clan-Bereich). */
    public const array GROUPS_ONLY_BLOCKS = ['B', 'C'];

    /** The island blocked on Demo-LAN Vorverkauf. */
    public const string BLOCKED_ISLAND = 'G';

    /** The places of the organisation's table, reserved by the organisers. */
    public const array ORGA_TABLE_REFS = ['O-1', 'O-2', 'O-3', 'O-4'];

    public const string ORGA_TABLE = 'Orga-Tisch';

    /** The zone whose rows a row ticket is offered first. */
    private const string CLAN_ZONE_REF = 'clan-bereich';

    /**
     * The stations, at the root of the plan in world millimetres, the
     * heading in degrees clockwise from the top edge (0 looks up).
     *
     * @var list<array{ref: string, label: string, type: StationType, x: int, y: int, heading: int}>
     */
    private const array STATIONS = [
        ['ref' => 'station-einlass', 'label' => 'Einlass', 'type' => StationType::Checkin, 'x' => 13000, 'y' => 22600, 'heading' => 0],
        ['ref' => 'station-infopoint', 'label' => 'Infopoint', 'type' => StationType::Infopoint, 'x' => 17500, 'y' => 22600, 'heading' => 0],
        ['ref' => 'station-turnierleitung', 'label' => 'Turnierleitung', 'type' => StationType::TournamentDesk, 'x' => 21100, 'y' => 2700, 'heading' => 180],
        ['ref' => 'station-kaffeebar', 'label' => 'Kaffeebar', 'type' => StationType::CoffeeBar, 'x' => 28250, 'y' => 3400, 'heading' => 240],
        ['ref' => 'station-abholung', 'label' => 'Abholung', 'type' => StationType::Pickup, 'x' => 31300, 'y' => 3400, 'heading' => 270],
    ];

    /** The row label of a block's first or second row: "Reihe A1". */
    public static function rowLabel(string $block, int $row): string
    {
        return "Reihe {$block}{$row}";
    }

    /**
     * The document for a stage's import, every id fresh.
     *
     * @return array<string, mixed>
     */
    public static function forStage(ShowcaseStage $stage): array
    {
        $document = self::reminted(self::template(), copied: false);
        $elements = $document['elements'];
        $blocked = $stage === ShowcaseStage::Presale ? self::BLOCKED_ISLAND : null;
        $rows = [];

        foreach (self::BLOCKS as $block) {
            foreach ([1, 2] as $row) {
                $rows["{$block}{$row}"] = [
                    'id' => (string) Str::ulid(),
                    'label' => self::rowLabel($block, $row),
                    'groupsOnly' => in_array($block, self::GROUPS_ONLY_BLOCKS, true),
                ];
            }
        }

        foreach ($elements as $index => $element) {
            if ($element['kind'] !== 'place' || ! preg_match('/^([A-H])-(\d{2})$/', (string) $element['ref'], $match)) {
                continue;
            }

            $elements[$index]['seatRowId'] = $rows[$match[1].((int) $match[2] <= 10 ? '1' : '2')]['id'];

            if ($match[1] === $blocked) {
                $elements[$index]['blocked'] = true;
            }
        }

        foreach (self::STATIONS as $station) {
            $elements[] = [
                'id' => (string) Str::ulid(),
                'kind' => 'station',
                'parentId' => null,
                'ref' => $station['ref'],
                'label' => $station['label'],
                'layer' => 'default',
                'x' => $station['x'],
                'y' => $station['y'],
                'rotation' => $station['heading'],
                'shape' => ['type' => 'point'],
                'stationType' => $station['type']->value,
                'active' => true,
            ];
        }

        $document['elements'] = $elements;
        $document['seatRows'] = array_values($rows);

        return $document;
    }

    /**
     * A copy of an existing plan's document: new ids, `originId` on every
     * element naming its source.
     *
     * @param  array<string, mixed>  $source
     * @return array<string, mixed>
     */
    public static function copyOf(array $source): array
    {
        return self::reminted($source, copied: true);
    }

    /**
     * Every category id the document's places use, mapped to the slug of
     * the target event's "Sitzplatz" (`ImportPlanDocument`'s `categoryMap`).
     *
     * @param  array<string, mixed>  $document
     * @return array<string, string>
     */
    public static function categoryMap(array $document): array
    {
        $map = [];

        foreach ($document['elements'] as $element) {
            if (is_string($element['resourceTypeId'] ?? null)) {
                $map[$element['resourceTypeId']] = self::CATEGORY_SLUG;
            }
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private static function template(): array
    {
        $document = json_decode((string) file_get_contents(__DIR__.'/saalplan.json'), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($document) || ! is_array($document['elements'] ?? null)) {
            throw new LogicException('saalplan.json is not a plan document.');
        }

        return $document;
    }

    /**
     * Re-mints every id (elements, parents, rows), the Clan-Bereich zone
     * first. With `$copied`, each element's `originId` is its old id.
     *
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    private static function reminted(array $document, bool $copied): array
    {
        /** @var list<array<string, mixed>> $elements */
        $elements = array_values($document['elements']);
        $ids = [];

        usort($elements, static fn (array $a, array $b): int => (($b['ref'] ?? null) === self::CLAN_ZONE_REF) <=> (($a['ref'] ?? null) === self::CLAN_ZONE_REF));

        foreach ($elements as $element) {
            $ids[(string) $element['id']] = (string) Str::ulid();
        }

        $rows = [];

        foreach ($document['seatRows'] ?? [] as $row) {
            $ids[(string) $row['id']] = (string) Str::ulid();
            $rows[] = ['id' => $ids[(string) $row['id']]] + $row;
        }

        foreach ($elements as $index => $element) {
            $old = (string) $element['id'];
            $element['id'] = $ids[$old];
            $element['parentId'] = isset($element['parentId']) ? ($ids[$element['parentId']] ?? throw new LogicException("The plan names a parent [{$element['parentId']}] it does not contain.")) : null;

            if (isset($element['seatRowId'])) {
                $element['seatRowId'] = $ids[$element['seatRowId']] ?? null;
            }

            if ($copied) {
                $element['originId'] = $old;
            }

            $elements[$index] = $element;
        }

        $document['elements'] = $elements;
        $document['seatRows'] = $rows;

        return $document;
    }
}
