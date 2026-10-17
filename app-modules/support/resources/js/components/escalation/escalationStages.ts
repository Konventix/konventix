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
    groupIds: string[];
    roleKeys: string[];
};

export type StagePayload = {
    stages: {
        delayMinutes: number;
        pauseAtNight: boolean;
        userIds: string[];
        groupIds: string[];
        roleKeys: string[];
    }[];
};

/** The three kinds of target a stage can hold. */
export type TargetKind = 'userIds' | 'groupIds' | 'roleKeys';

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
            groupIds: [],
            roleKeys: [],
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

export function addTarget(
    stages: readonly StageDraft[],
    stageIndex: number,
    kind: TargetKind,
    value: string,
): StageDraft[] {
    return stages.map((stage, index) =>
        index === stageIndex && !stage[kind].includes(value)
            ? { ...stage, [kind]: [...stage[kind], value] }
            : stage,
    );
}

export function removeTarget(
    stages: readonly StageDraft[],
    stageIndex: number,
    kind: TargetKind,
    value: string,
): StageDraft[] {
    return stages.map((stage, index) =>
        index === stageIndex
            ? { ...stage, [kind]: stage[kind].filter((item) => item !== value) }
            : stage,
    );
}

export function removeMember(
    stages: readonly StageDraft[],
    stageIndex: number,
    userId: string,
): StageDraft[] {
    return removeTarget(stages, stageIndex, 'userIds', userId);
}

/** Takes a deleted group out of every stage. */
export function dropGroup(
    stages: readonly StageDraft[],
    groupId: string,
): StageDraft[] {
    return stages.map((stage) => ({
        ...stage,
        groupIds: stage.groupIds.filter((id) => id !== groupId),
    }));
}

/** How many stages use the group. */
export function groupUsage(
    stages: readonly StageDraft[],
    groupId: string,
): number {
    return stages.filter((stage) => stage.groupIds.includes(groupId)).length;
}

/**
 * True when nobody would be paged: no people, every listed group unknown or
 * empty, every listed role unknown or without holders.
 */
export function reachesNobody(
    stage: Pick<StageDraft, 'userIds' | 'groupIds' | 'roleKeys'>,
    groups: { id: string; members: unknown[] }[],
    roles: { key: string; holderCount: number }[],
): boolean {
    if (stage.userIds.length > 0) {
        return false;
    }

    const groupReaches = stage.groupIds.some(
        (id) =>
            (groups.find((group) => group.id === id)?.members.length ?? 0) > 0,
    );
    const roleReaches = stage.roleKeys.some(
        (key) => (roles.find((role) => role.key === key)?.holderCount ?? 0) > 0,
    );

    return !groupReaches && !roleReaches;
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
            groupIds: stage.groupIds,
            roleKeys: stage.roleKeys,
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

/**
 * The error under one field of a stage: the stage-level one, or else the
 * first per-entry one (`stages.N.field.M`).
 */
export function stageError(
    errors: Record<string, string | undefined>,
    index: number,
    field: 'delayMinutes' | 'groupIds' | 'roleKeys' | 'targets',
): string | undefined {
    const key = `stages.${index}.${field}`;

    if (errors[key] !== undefined) {
        return errors[key];
    }

    const entry = Object.keys(errors).find(
        (name) => name.startsWith(`${key}.`) && errors[name] !== undefined,
    );

    return entry === undefined ? undefined : errors[entry];
}
