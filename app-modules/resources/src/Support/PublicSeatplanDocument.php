<?php

declare(strict_types=1);

namespace Konventix\Resources\Support;

use Konventix\Resources\Data\PlanDocumentData;
use Konventix\Resources\Data\PlanElementData;
use Konventix\Resources\Enums\ElementKind;

/**
 * The part of a plan document the public may see (D-RES-07): what a visitor
 * needs to read the hall — zones, groups, places, fixtures, annotations and
 * the stations that are in use — and nothing the editor keeps for itself.
 *
 * A **whitelist twice over**. By kind: anything that is not one of those
 * kinds (a future cable or utility node) never reaches the page, and neither
 * does an inactive station (a desk that is switched off is not on offer,
 * `Station::scopeAvailable()`). By field: each kept element is rebuilt
 * from the fields the scene reads, so the editor's bookkeeping — the lock,
 * the generator origin, the "moved by hand" flag, a group's layout and label
 * schema, the layer — stays in the console. An element whose parent was
 * dropped goes with it, so the scene never meets a dangling parent.
 *
 * Pure: no query, no cache, no brand. `Support\PublicSeatplanReader` calls it
 * when it builds the cached answer.
 */
final class PublicSeatplanDocument
{
    /** @var list<ElementKind> */
    private const array KINDS = [
        ElementKind::Zone,
        ElementKind::Group,
        ElementKind::Place,
        ElementKind::Fixture,
        ElementKind::Annotation,
        ElementKind::Station,
    ];

    public function of(PlanDocumentData $document): PlanDocumentData
    {
        $kept = array_values(array_filter(
            $document->elements,
            fn (PlanElementData $element): bool => in_array($element->kind, self::KINDS, true)
                && ($element->kind !== ElementKind::Station || $element->active !== false),
        ));

        // A child of a dropped element goes too, to a fixed point: a parent
        // chain is short, and the document is not trusted to list parents
        // before children.
        do {
            $ids = array_flip(array_map(static fn (PlanElementData $element): string => $element->id, $kept));
            $before = count($kept);
            $kept = array_values(array_filter(
                $kept,
                static fn (PlanElementData $element): bool => $element->parentId === null || isset($ids[$element->parentId]),
            ));
        } while (count($kept) !== $before);

        return new PlanDocumentData(
            schema: $document->schema,
            elements: array_map($this->publicElement(...), $kept),
        );
    }

    private function publicElement(PlanElementData $element): PlanElementData
    {
        return new PlanElementData(
            id: $element->id,
            kind: $element->kind,
            x: $element->x,
            y: $element->y,
            shape: $element->shape,
            parentId: $element->parentId,
            ref: $element->ref,
            label: $element->label,
            layer: 'default',
            rotation: $element->rotation,
            locked: false,
            originId: null,
            token: $element->token,
            layout: null,
            labelSchema: null,
            resourceTypeId: $element->resourceTypeId,
            accessible: $element->accessible,
            detached: false,
            blocked: $element->blocked,
            fixtureType: $element->fixtureType,
            text: $element->text,
            fontSizeMm: $element->fontSizeMm,
            stationType: $element->stationType,
            active: $element->active,
        );
    }
}
