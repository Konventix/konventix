/**
 * Pure helpers behind the escalation settings page (#464). The server stores
 * a list whose order is the position, so moving a stage is reordering this
 * array and saving; `key` only keeps Vue's list identity stable.
 */
export type StageDraft = {
    key: string;
    delayMinutes: number;
    pauseAtNight: boolean;
    userIds: string[];
};

export type StagePayload = {
    stages: {
        delayMinutes: number;
        pauseAtNight: boolean;
        userIds: string[];
    }[];
};

const MIN_DELAY = 5;
const FIRST_DEFAULT = 0;
const SECOND_DEFAULT = 30;
const LATER_DEFAULT = 240;

function defaultDelayAt(index: number): number {
    if (index === 0) {
        return FIRST_DEFAULT;
    }

    return index === 1 ? SECOND_DEFAULT : LATER_DEFAULT;
}

export function addStage(stages: readonly StageDraft[]): StageDraft[] {
    return [
        ...stages,
        {
            key: crypto.randomUUID(),
            delayMinutes: defaultDelayAt(stages.length),
            pauseAtNight: stages.length > 0,
            userIds: [],
        },
    ];
}

/** Moves one item; a move off either end returns the list unchanged. */
export function moveStage<T>(
    items: readonly T[],
    index: number,
    direction: -1 | 1,
): T[] {
    const next = [...items];
    const target = index + direction;

    if (
        index < 0 ||
        index >= items.length ||
        target < 0 ||
        target >= items.length
    ) {
        return next;
    }

    [next[index], next[target]] = [next[target], next[index]];

    return next;
}

export function removeMember(
    stages: readonly StageDraft[],
    stageIndex: number,
    userId: string,
): StageDraft[] {
    return stages.map((stage, index) =>
        index === stageIndex
            ? {
                  ...stage,
                  userIds: stage.userIds.filter((id) => id !== userId),
              }
            : stage,
    );
}

/**
 * Stage one keeps its own delay (0 = at once) and night pause; a later stage
 * whose delay is below the minimum (a former stage one that was moved down)
 * gets the default for its position.
 */
export function normaliseStages(stages: readonly StageDraft[]): StageDraft[] {
    return stages.map((stage, index) => {
        if (index === 0) {
            return stage.delayMinutes < 0
                ? { ...stage, delayMinutes: 0 }
                : stage;
        }

        return stage.delayMinutes < MIN_DELAY
            ? { ...stage, delayMinutes: defaultDelayAt(index) }
            : stage;
    });
}

export function toPayload(stages: readonly StageDraft[]): StagePayload {
    return {
        stages: normaliseStages(stages).map((stage) => ({
            delayMinutes: stage.delayMinutes,
            pauseAtNight: stage.pauseAtNight,
            userIds: stage.userIds,
        })),
    };
}

export type MemberInfoMap = Record<
    string,
    { name: string | null; email: string | null; lacksAccess: string[] }
>;

/** Stores a picked search hit (with its access warning) by id; a repeat pick refreshes it. */
export function rememberMember(
    info: MemberInfoMap,
    hit: { id: string; name: string; email: string; lacksAccess?: string[] },
): MemberInfoMap {
    return {
        ...info,
        [hit.id]: {
            name: hit.name,
            email: hit.email,
            lacksAccess: hit.lacksAccess ?? [],
        },
    };
}

/**
 * The error to show under a stage's people: the stage-level one, or else the
 * first per-person one (`stages.N.userIds.M`, e.g. a malformed id).
 */
export function memberError(
    errors: Record<string, string | undefined>,
    index: number,
): string | undefined {
    const key = `stages.${index}.userIds`;

    if (errors[key] !== undefined) {
        return errors[key];
    }

    const personKey = Object.keys(errors).find(
        (name) => name.startsWith(`${key}.`) && errors[name] !== undefined,
    );

    return personKey === undefined ? undefined : errors[personKey];
}
