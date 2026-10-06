<?php

declare(strict_types=1);

namespace Konventix\Competition\Enums;

/**
 * What a row of `competition_match_history` records (design §8.6).
 *
 * "Die nachvollziehbare Historie pro Match" #116 asks for, delivered without
 * the chat: every step a match went through, who did it, and what it said —
 * shown to both sides and to the desk on the match detail page.
 *
 * The set is closed and complete as §8.6 lists it, including kinds
 * Competition's own flows do not write:
 *
 * - `CheckedIn` — a per-match check-in. Check-in in this slice is per
 *   competition (§6), so the kind is reserved for the desk slice that gives a
 *   match its own gate.
 * - `SessionLive` / `SessionFailed` — GameOps' (#115): written only by the
 *   listeners that consume GameOps' session events, never by a Competition
 *   flow — which is what `isWrittenByCompetition()` still answers.
 * - `SessionResult` — GameOps' result, kept on the timeline as a note when a
 *   competition's results mode is `off` (0.21.0, spec A8).
 *
 * The four `ServerResult*` kinds are Competition's own: they follow a
 * game-server result through `sides_confirm` and `desk_confirm`.
 *
 * A kind is a plain string column rather than a database enum: a new kind is
 * a case here, not a migration.
 */
enum MatchHistoryKind: string
{
    /** The match was given a time for the first time. */
    case Scheduled = 'scheduled';

    /** An existing `scheduled_at` moved. */
    case Rescheduled = 'rescheduled';

    /**
     * Somebody started the match (board design §4.4): a side member, the
     * desk or the board. `session_live` stays GameOps' own kind and is
     * written beside this one when the handler is the starter.
     */
    case Started = 'started';

    /** Reserved: a per-match check-in. Nothing writes this in 0.9. */
    case CheckedIn = 'checked_in';

    /** One side submitted a result (§8.2). */
    case Reported = 'reported';

    /** The other side agreed with it (§8.2). */
    case Confirmed = 'confirmed';

    /** The two sides disagree, or a side contests (§8.4). */
    case Disputed = 'disputed';

    /** The desk decided a dispute, with its mandatory note (§8.4). */
    case Resolved = 'resolved';

    /** A result was written to the match, whoever agreed it. */
    case Recorded = 'recorded';

    /** The desk rewrote a recorded result (§8.5). */
    case Corrected = 'corrected';

    /** An upstream correction took this match's result away (§8.5). */
    case VoidedByCorrection = 'voided_by_correction';

    /** The match will not be played. */
    case Cancelled = 'cancelled';

    /** GameOps' (#115): written by Competition's GameOps consumers (Listeners\ProjectMatchSessionLive, ProjectSessionState, RecordReportedResult), never by Competition's own flows. */
    case SessionLive = 'session_live';

    /** GameOps' (#115): written by Competition's GameOps consumers (Listeners\ProjectMatchSessionLive, ProjectSessionState, RecordReportedResult), never by Competition's own flows. */
    case SessionFailed = 'session_failed';

    /** A game-server result waits for both sides (`sides_confirm`) or the desk (`desk_confirm`), spec A8. */
    case ServerResultPending = 'server_result_pending';

    /** A side, or the desk, confirmed the pending game-server result. */
    case ServerResultConfirmed = 'server_result_confirmed';

    /** The sides did not both confirm within the window; the report went to the desk. */
    case ServerResultEscalated = 'server_result_escalated';

    /** The desk turned the game-server result down; the match is left to normal reporting. */
    case ServerResultRejected = 'server_result_rejected';

    /** `off`: what the game server reported, kept on the timeline only. Written by `RecordReportedResult`. */
    case SessionResult = 'session_result';

    /**
     * Whether this module writes the kind at all.
     *
     * Four of the nineteen are written by no Competition flow — two of them
     * GameOps' session kinds, one GameOps' result kept as a note, one a
     * per-match check-in that does not exist yet — and a test asserts that a
     * played-out match writes none of them, so "reserved" stays a fact rather
     * than a comment.
     */
    public function isWrittenByCompetition(): bool
    {
        return ! in_array($this, [self::CheckedIn, self::SessionLive, self::SessionFailed, self::SessionResult], true);
    }
}
