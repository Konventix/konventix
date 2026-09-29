import type { AxisRange } from './boardAxis';

/**
 * Drag arithmetic (board design §7.3): moving a block sets its planned start
 * snapped to five minutes; dragging its right edge scales every round's
 * turnaround and reserve proportionally to the new width, never below the
 * round's play time. Nothing here writes: the page holds the result as a
 * pending change behind the unsaved-changes guard (ADR-0038).
 */
export const SNAP_MINUTES = 5;

const MINUTE = 60_000;

export type RoundSize = {
    key: string;
    turnaround: number;
    reserve: number;
    playMinutes: number;
};

export type StagePlanPayload = {
    plannedStartsAt: string | null;
    turnaroundMinutes: number;
    reserveMinutes: number;
    entrantCountOverride: number | null;
    leaderboardMinutes: number | null;
    calibrate: boolean;
    notes: string | null;
    roundOverrides: Record<string, { turnaround?: number; reserve?: number }>;
};

export function snap(time: number, minutes = SNAP_MINUTES): number {
    const step = minutes * MINUTE;

    return Math.round(time / step) * step;
}

export function movedStart(
    original: number,
    deltaPx: number,
    event: AxisRange,
    width: number,
): number {
    const perPixel = width <= 0 ? 0 : (event.end - event.start) / width;

    return snap(original + deltaPx * perPixel);
}

export function scaleRounds(
    rounds: RoundSize[],
    oldSpanMinutes: number,
    newSpanMinutes: number,
): Record<string, { turnaround: number; reserve: number }> {
    const factor =
        oldSpanMinutes <= 0 ? 1 : Math.max(0, newSpanMinutes) / oldSpanMinutes;

    return Object.fromEntries(
        rounds.map((round) => [
            round.key,
            {
                turnaround: Math.max(
                    round.playMinutes,
                    Math.round(round.turnaround * factor),
                ),
                reserve: Math.max(0, Math.round(round.reserve * factor)),
            },
        ]),
    );
}

export function planPayload(
    plan: Konventix.Competition.Data.BoardPlanData,
    changes: {
        plannedStartsAt?: string | null;
        roundOverrides?: Record<
            string,
            { turnaround?: number; reserve?: number }
        >;
    },
): StagePlanPayload {
    const current = Array.isArray(plan.roundOverrides)
        ? {}
        : (plan.roundOverrides as Record<
              string,
              { turnaround?: number; reserve?: number }
          >);

    return {
        plannedStartsAt:
            changes.plannedStartsAt !== undefined
                ? changes.plannedStartsAt
                : plan.plannedStartsAt,
        turnaroundMinutes: plan.turnaroundMinutes,
        reserveMinutes: plan.reserveMinutes,
        entrantCountOverride: plan.entrantCountOverride,
        leaderboardMinutes: plan.leaderboardMinutes,
        calibrate: plan.calibrate,
        notes: plan.notes,
        roundOverrides: { ...current, ...(changes.roundOverrides ?? {}) },
    };
}
