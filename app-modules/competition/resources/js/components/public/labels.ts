import { trans } from 'laravel-vue-i18n';

/**
 * The words the public and participant pages print for enum values
 * (ADR-0068). An unknown value falls through as itself rather than as
 * nothing, so a case added on the server is visible before it is named here.
 *
 * Each label is looked up when it is asked for, never at import time: the
 * catalog is loaded after the modules are imported.
 */
function statuses(): Record<string, string> {
    return {
        published: trans('Signup open'),
        signup_closed: trans('Signup closed'),
        running: trans('Running'),
        finished: trans('Finished'),
        cancelled: trans('Called off'),
    };
}

function formats(): Record<string, string> {
    return {
        single_elimination: trans('Single elimination'),
        double_elimination: trans('Double elimination'),
        round_robin: trans('Round robin'),
        group_stage: trans('Group stage'),
        swiss: trans('Swiss'),
        grand_prix: trans('Grand Prix'),
        leaderboard: trans('Leaderboard'),
    };
}

function matchStates(): Record<string, string> {
    return {
        pending: trans('Open'),
        scheduled: trans('Scheduled'),
        live: trans('Live'),
        finished: trans('Finished'),
        cancelled: trans('Called off'),
    };
}

function historyKinds(): Record<string, string> {
    return {
        scheduled: trans('Scheduled'),
        rescheduled: trans('Rescheduled'),
        started: trans('Match started'),
        checked_in: trans('Checked in'),
        reported: trans('Result reported'),
        confirmed: trans('Result confirmed'),
        disputed: trans('In dispute'),
        resolved: trans('Dispute resolved'),
        recorded: trans('Result recorded'),
        corrected: trans('Result corrected'),
        voided_by_correction: trans('Voided by a correction'),
        cancelled: trans('Called off'),
        session_live: trans('Server started'),
        session_failed: trans('Server error'),
        server_result_pending: trans(
            'Game server result waiting for confirmation',
        ),
        server_result_confirmed: trans('Game server result confirmed'),
        server_result_escalated: trans('Game server result handed to the desk'),
        server_result_rejected: trans('Game server result rejected'),
        session_result: trans('Game server result noted'),
    };
}

export function statusLabel(status: string): string {
    return statuses()[status] ?? status;
}

/**
 * A competition's state as the console names it — every state, including
 * the draft the public never sees.
 */
export function consoleStatusLabel(status: string): string {
    const labels: Record<string, string> = {
        draft: trans('Draft'),
        published: trans('Published'),
        signup_closed: trans('Signup closed'),
        running: trans('Running'),
        finished: trans('Finished'),
        cancelled: trans('Called off'),
    };

    return labels[status] ?? status;
}

/** What a discipline is (`DisciplineKind`). */
export function disciplineKindLabel(kind: string): string {
    const labels: Record<string, string> = {
        video_game: trans('Video game'),
        tabletop: trans('Tabletop'),
        quiz: trans('Quiz'),
        judged: trans('Judged'),
    };

    return labels[kind] ?? kind;
}

/** A team's standing in a competition (`EntrantState`). */
export function entrantStateLabel(state: string): string {
    const labels: Record<string, string> = {
        incomplete: trans('Not complete yet'),
        registered: trans('Signed up'),
        checked_in: trans('Checked in'),
        withdrawn: trans('Withdrawn'),
        disqualified: trans('Disqualified'),
    };

    return labels[state] ?? state;
}

/** Why a team left the field (`WithdrawalReason`), for the console. */
export function withdrawalReasonLabel(reason: string): string {
    const labels: Record<string, string> = {
        incomplete_roster: trans('roster incomplete at signup close'),
        captain_withdrew: trans('withdrawn by the captain'),
        organizer_withdrew: trans('withdrawn by the organizers'),
        disqualified: trans('disqualified'),
        // D-CMP-39: the only player's ticket is no longer valid.
        ticket_lost: trans('withdrawn because the ticket is no longer valid'),
    };

    return labels[reason] ?? reason;
}

/** Who checks a team in (`CheckInMode`). */
export function checkInModeLabel(mode: string): string {
    const labels: Record<string, string> = {
        none: trans('No check-in'),
        self_service: trans('Self-service'),
        desk: trans('At the desk'),
    };

    return labels[mode] ?? mode;
}

/** Who reports results (`ResultSubmissionMode`). */
export function resultSubmissionModeLabel(mode: string): string {
    const labels: Record<string, string> = {
        desk_only: trans('The desk only'),
        participants: trans('The participants'),
    };

    return labels[mode] ?? mode;
}

/** What a result the game server reports does (`GameServerResultMode`, spec A8). */
export function gameServerResultsLabel(mode: string): string {
    const labels: Record<string, string> = {
        automatic: trans('Take it over automatically'),
        sides_confirm: trans('Both teams confirm it'),
        desk_confirm: trans('The desk confirms it'),
        off: trans('Only note it in the match history'),
    };

    return labels[mode] ?? mode;
}

/** Whether a result carries a proof image (`ProofPolicy`). */
export function proofPolicyLabel(policy: string): string {
    const labels: Record<string, string> = {
        none: trans('No proof'),
        optional: trans('Optional'),
        required: trans('Required'),
    };

    return labels[policy] ?? policy;
}

/** A competition's rank on the tournament board (`CompetitionPriority`, #790). */
export function priorityLabel(priority: string): string {
    const labels: Record<string, string> = {
        high: trans('High'),
        normal: trans('Normal'),
        low: trans('Low'),
    };

    return labels[priority] ?? priority;
}

export function formatLabel(format: string | null): string {
    return format === null ? '—' : (formats()[format] ?? format);
}

export function matchStateLabel(state: string): string {
    return matchStates()[state] ?? state;
}

export function historyLabel(kind: string): string {
    return historyKinds()[kind] ?? kind;
}

/**
 * A history row's head: the kind, then the team it is about. A team's
 * confirm of a game-server result reads as that team confirming (spec A8),
 * so one side's confirm never looks like the result being confirmed; the
 * desk's confirm has no team and keeps the plain label.
 */
export function historyRowLabel(kind: string, teamName: string | null): string {
    if (kind === 'server_result_confirmed' && teamName) {
        return trans(':team confirmed the game server result.', {
            team: teamName,
        });
    }

    return teamName
        ? `${historyLabel(kind)} · ${teamName}`
        : historyLabel(kind);
}

/** "1v1", "5v5" — how a LAN names a team size. */
export function teamSizeLabel(size: number): string {
    return `${size}v${size}`;
}
