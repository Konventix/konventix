export type CodeAction = 'process' | 'close-and-process' | 'ignore';

/**
 * What the door does with a code that arrives now. A green verdict is only a
 * confirmation, so the next guest's code closes it and is processed at once;
 * yellow (checks owed) and red (needs a tap) are never talked over, and a
 * scan already being recorded is not interleaved with another.
 */
export function codeAction(
    verdictKind: 'green' | 'yellow' | 'red' | null,
    handling: boolean,
): CodeAction {
    if (handling) {
        return 'ignore';
    }

    if (verdictKind === null) {
        return 'process';
    }

    return verdictKind === 'green' ? 'close-and-process' : 'ignore';
}

/**
 * The server validates each scan's token as `max:2048` and refuses the whole
 * batch with a 422 when one is longer (EntranceController). A code beyond it
 * is never a ticket, and queued it would block every scan behind it for good,
 * so it is answered locally and never enqueued.
 */
export const MAX_CODE_LENGTH = 2048;

export function isOversizedCode(code: string): boolean {
    return code.length > MAX_CODE_LENGTH;
}
