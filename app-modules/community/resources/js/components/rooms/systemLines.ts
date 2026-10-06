import { trans } from 'laravel-vue-i18n';
import { formatDateTime } from '@/lib/datetime';

/**
 * The closed catalogue a system line is rendered from (spec A3.3, A6): the
 * server stores a timeline kind (`MatchHistoryKind`) and non-personal params
 * — side positions (`side`, `winnerSide`, `previousWinnerSide`), scores keyed
 * by position, times — and the client words them in the reader's language,
 * resolving positions to the side names the page already shows. Every param
 * is optional: a sentence drops what is absent rather than printing a gap,
 * and a kind this client does not know yet (a newer server) still reads as
 * a sentence.
 *
 * `trans()` is called inside the functions only, never at module level
 * (ADR-0068).
 */
type Params = Record<string, unknown>;

function hasPosition(params: Params, key: string): boolean {
    const position = params[key];

    return typeof position === 'number' || typeof position === 'string';
}

function sideName(
    params: Params,
    key: string,
    names: Record<string, string>,
): string {
    if (!hasPosition(params, key)) {
        return trans('A side');
    }

    const position = String(params[key]);

    return names[position] ?? trans('Side :side', { side: position });
}

/** `2:1` in slot order; a list (positions from 0) or an object keyed by position. */
function scoreLine(params: Params): string | null {
    const scores = params.scores;

    if (scores === null || typeof scores !== 'object') {
        return null;
    }

    const entries = Object.entries(scores as Record<string, unknown>);

    if (entries.length === 0) {
        return null;
    }

    return entries
        .sort(([a], [b]) => Number(a) - Number(b))
        .map(([, value]) => (typeof value === 'number' ? String(value) : '–'))
        .join(':');
}

function timeOf(params: Params, key: string): string | null {
    const value = params[key];

    return typeof value === 'string' && value !== ''
        ? formatDateTime(value)
        : null;
}

/** "…: 2:1, Team A wins." / "…: 2:1." / "…: Team A wins." / null. */
function outcome(
    params: Params,
    names: Record<string, string>,
): { score: string | null; winner: string | null } {
    return {
        score: scoreLine(params),
        winner: hasPosition(params, 'winnerSide')
            ? sideName(params, 'winnerSide', names)
            : null,
    };
}

function recorded(params: Params, names: Record<string, string>): string {
    const { score, winner } = outcome(params, names);

    if (score !== null && winner !== null) {
        return trans('Result recorded: :score, :winner wins.', {
            score,
            winner,
        });
    }

    if (score !== null) {
        return trans('Result recorded: :score.', { score });
    }

    if (winner !== null) {
        return trans('Result recorded: :winner wins.', { winner });
    }

    return trans('The result was recorded.');
}

function resolved(params: Params, names: Record<string, string>): string {
    const { score, winner } = outcome(params, names);

    if (score !== null && winner !== null) {
        return trans(
            'The organisers decided the dispute: :score, :winner wins.',
            { score, winner },
        );
    }

    if (score !== null) {
        return trans('The organisers decided the dispute: :score.', {
            score,
        });
    }

    if (winner !== null) {
        return trans('The organisers decided the dispute: :winner wins.', {
            winner,
        });
    }

    return trans('The organisers decided the dispute.');
}

/** `previousWinnerSide` is optional: named only when it is there and differs. */
function corrected(params: Params, names: Record<string, string>): string {
    const { winner } = outcome(params, names);

    if (winner === null) {
        return trans('The organisers corrected the result.');
    }

    if (
        hasPosition(params, 'previousWinnerSide') &&
        String(params.previousWinnerSide) !== String(params.winnerSide)
    ) {
        return trans(
            'The organisers corrected the result: :winner wins instead of :previous.',
            {
                winner,
                previous: sideName(params, 'previousWinnerSide', names),
            },
        );
    }

    return trans('The organisers corrected the result: :winner wins.', {
        winner,
    });
}

export function systemLineText(
    kind: string,
    params: Params,
    names: Record<string, string>,
): string {
    const side = (): string => sideName(params, 'side', names);

    switch (kind) {
        case 'scheduled': {
            const time = timeOf(params, 'scheduledAt');

            return time === null
                ? trans('The match was scheduled.')
                : trans('The match is scheduled for :time.', { time });
        }
        case 'rescheduled': {
            const time = timeOf(params, 'scheduledAt');

            return time === null
                ? trans('The match was rescheduled.')
                : trans('The match was moved to :time.', { time });
        }
        case 'started':
            return trans('The match has started.');
        case 'checked_in':
            return trans(':side checked in.', { side: side() });
        case 'reported': {
            const score = scoreLine(params);

            return score === null
                ? trans(':side reported a result.', { side: side() })
                : trans(':side reported :score.', { side: side(), score });
        }
        case 'confirmed':
            return trans(':side confirmed the result.', { side: side() });
        case 'disputed':
            return trans(':side disputed the result. The organisers decide.', {
                side: side(),
            });
        case 'resolved':
            return resolved(params, names);
        case 'recorded':
            return recorded(params, names);
        case 'corrected':
            return corrected(params, names);
        case 'voided_by_correction':
            return trans(
                'A correction voided this result; the match is played again.',
            );
        case 'cancelled':
            return trans('The match was cancelled.');
        case 'session_live':
            return trans('The game server is live.');
        case 'session_failed':
            return trans('The game server reported a problem.');
        case 'server_result_pending':
            return trans('Game server result waiting for confirmation');
        case 'server_result_confirmed':
            // A side's confirm names the side; the desk's has none (spec A8).
            return hasPosition(params, 'side')
                ? trans(':side confirmed the game server result.', {
                      side: side(),
                  })
                : trans('Game server result confirmed');
        case 'server_result_escalated':
            return trans('Game server result handed to the desk');
        case 'server_result_rejected':
            return trans('Game server result rejected');
        case 'session_result':
            return trans('Game server result noted');
        default:
            return trans('The match was updated.');
    }
}
