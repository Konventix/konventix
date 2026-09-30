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
