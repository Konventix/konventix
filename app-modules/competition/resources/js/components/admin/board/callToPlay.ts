/**
 * Which "Ask them to play" buttons the board offers (#375): a round whose
 * matches are all live or settled, or still waiting for a side, has nobody
 * left to call, so its button is hidden rather than pressed into a "Nobody to
 * call." toast. The server answers the same question (`CallToPlay` returns 0
 * and records nothing).
 */
type Callable = { callableMatches: number };

export function canCallRound(round: Callable): boolean {
    return round.callableMatches > 0;
}

export function canCallBlock(rounds: Callable[]): boolean {
    return rounds.some(canCallRound);
}
