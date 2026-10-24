import { trans } from 'laravel-vue-i18n';

/**
 * The `ticket-stats` editor's pure parts (no live preview exists: the editor
 * shows a placeholder with a sentence saying what the block will show). Looked
 * up per call, never at import time: the catalog loads after the modules.
 */
type Block = Konventix.Registration.Data.TicketStatsBlockData;
type EditorType = Konventix.Registration.Data.TicketStatsEditorTypeData;
type Options = Konventix.Registration.Data.TicketStatsEditorOptionsData;

/**
 * The registration types of one event, as the editor offers them. The
 * options carry every type of the brand's events, grouped here under the
 * event the composer's shared `events` list put in the block.
 */
export function typesOfEvent(
    options: Options | undefined,
    eventId: string,
): EditorType[] {
    return (options?.types ?? []).filter((type) => type.eventId === eventId);
}

/**
 * The selection with one type ticked or unticked, in the order the editor
 * lists the types and without a type of another event.
 */
export function withTypeToggled(
    available: EditorType[],
    selected: string[],
    typeId: string,
    checked: boolean,
): string[] {
    const next = new Set(selected);

    if (checked) {
        next.add(typeId);
    } else {
        next.delete(typeId);
    }

    return available.map((type) => type.id).filter((id) => next.has(id));
}

/** Whether a selected type is reachable by link or invitation only. */
export function namesAHiddenType(
    available: EditorType[],
    selected: string[],
): boolean {
    return available.some(
        (type) => selected.includes(type.id) && type.visibility !== 'public',
    );
}

/**
 * One sentence on what the block will show, for the editor's placeholder.
 *
 * A stored selection can name a type the picker no longer offers (a type
 * that grants neither an admission nor a seat, D-REG-34, or one that is
 * gone): the page counts none of those, so a selection that is only such
 * types shows nothing — and the sentence says so instead of promising the
 * sum over every type.
 */
export function editorSummary(
    block: Block,
    eventName: string | null,
    available: EditorType[],
): string {
    if (eventName === null) {
        return trans('Choose an event to see what this block will show.');
    }

    const names = available
        .filter((type) => block.registrationTypeIds.includes(type.id))
        .map((type) => type.name)
        .join(', ');

    let scope: string;

    if (block.mode === 'types') {
        scope =
            names === ''
                ? trans('Choose at least one registration type to list.')
                : trans(
                      'Tickets sold for :event, one line per registration type: :types.',
                      { event: eventName, types: names },
                  );
    } else if (names === '' && block.registrationTypeIds.length > 0) {
        scope = trans(
            'The selected registration types are no longer offered, so this block shows nothing.',
        );
    } else {
        scope =
            names === ''
                ? trans(
                      'Tickets sold for :event, as one sum over every registration type.',
                      { event: eventName },
                  )
                : trans('Tickets sold for :event, as one sum over :types.', {
                      event: eventName,
                      types: names,
                  });
    }

    const display =
        block.display === 'numbers'
            ? trans('Exact numbers with a bar.')
            : block.fewLeftThreshold > 0
              ? trans(
                    'Status only (available, only a few left, sold out); “only a few left” at :count places left or fewer.',
                    { count: String(block.fewLeftThreshold) },
                )
              : trans(
                    'Status only (available, sold out); “only a few left” is never shown.',
                );

    return `${scope} ${display}`;
}
