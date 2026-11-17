import { describe, expect, it } from 'vitest';
import {
    addStage,
    memberError,
    moveStage,
    normaliseStages,
    rememberMember,
    addTarget,
    dropGroup,
    groupUsage,
    reachesNobody,
    stageError,
    removeMember,
    removeTarget,
    toPayload,
    toggleBrand,
} from './chainStages';
import type { StageDraft } from './chainStages';

const stage = (
    key: string,
    delay: number,
    users: string[] = ['u'],
): StageDraft => ({
    key,
    delayMinutes: delay,
    pauseAtNight: true,
    userIds: users,
    groupIds: [],
    roleKeys: [],
    brandIds: null,
    includesOnCall: false,
});

describe('chainStages', () => {
    it('adds stage two with 30 minutes and later stages with 240', () => {
        let stages = addStage([stage('a', 0)]);
        expect(stages[1].delayMinutes).toBe(30);
        stages = addStage(stages);
        expect(stages[2].delayMinutes).toBe(240);
        expect(stages[1].pauseAtNight && stages[2].pauseAtNight).toBe(true);
    });

    it('moves a stage up and down and ignores moves off either end', () => {
        const list = [stage('a', 0), stage('b', 30), stage('c', 240)];
        expect(moveStage(list, 1, -1).map((s) => s.key)).toEqual([
            'b',
            'a',
            'c',
        ]);
        expect(moveStage(list, 1, 1).map((s) => s.key)).toEqual([
            'a',
            'c',
            'b',
        ]);
        expect(moveStage(list, 0, -1).map((s) => s.key)).toEqual([
            'a',
            'b',
            'c',
        ]);
        expect(moveStage(list, 2, 1).map((s) => s.key)).toEqual([
            'a',
            'b',
            'c',
        ]);
    });

    it('adds a first stage at once without a pause', () => {
        expect(addStage([])[0]).toMatchObject({
            delayMinutes: 0,
            pauseAtNight: false,
        });
    });

    it('normalises: stage one keeps its delay and pause; a moved zero-delay stage gets a default', () => {
        const swapped = normaliseStages(
            moveStage([stage('a', 0), stage('b', 30)], 0, 1),
        );

        expect(swapped[0]).toMatchObject({
            key: 'b',
            delayMinutes: 30,
            pauseAtNight: true,
        });
        expect(swapped[1]).toMatchObject({ key: 'a', delayMinutes: 30 });
    });

    it('removes a member and drops nothing else', () => {
        const list = [stage('a', 0, ['x', 'y'])];
        expect(removeMember(list, 0, 'x')[0].userIds).toEqual(['y']);
    });

    it('builds the payload with the delivery, people, groups, roles, brands and on call', () => {
        expect(
            toPayload('chain', [
                {
                    ...stage('a', 0),
                    groupIds: ['g'],
                    roleKeys: ['name:Technik'],
                    brandIds: ['b1'],
                    includesOnCall: true,
                },
            ]),
        ).toEqual({
            delivery: 'chain',
            stages: [
                {
                    delayMinutes: 0,
                    pauseAtNight: true,
                    userIds: ['u'],
                    groupIds: ['g'],
                    roleKeys: ['name:Technik'],
                    brandIds: ['b1'],
                    includesOnCall: true,
                },
            ],
        });
    });

    it('limits a stage to brands and lifts the limit when every or no brand is ticked', () => {
        const all = ['b1', 'b2', 'b3'];
        let list = toggleBrand([stage('a', 0)], 0, 'b2', all);
        expect(list[0].brandIds).toEqual(['b1', 'b3']);
        list = toggleBrand(list, 0, 'b1', all);
        expect(list[0].brandIds).toEqual(['b3']);
        expect(toggleBrand(list, 0, 'b3', all)[0].brandIds).toBeNull();
        expect(toggleBrand(list, 0, 'b2', all)[0].brandIds).toEqual([
            'b3',
            'b2',
        ]);
        expect(
            toggleBrand(toggleBrand(list, 0, 'b2', all), 0, 'b1', all)[0]
                .brandIds,
        ).toBeNull();
    });

    it('counts the on-call roster as somebody', () => {
        expect(
            reachesNobody(
                { ...stage('a', 0, []), includesOnCall: true },
                [],
                [],
            ),
        ).toBe(false);
    });

    it('adds a target once and removes only that one', () => {
        let list = [stage('a', 0)];
        list = addTarget(list, 0, 'groupIds', 'g1');
        list = addTarget(list, 0, 'groupIds', 'g1');
        expect(list[0].groupIds).toEqual(['g1']);

        list = addTarget(
            addTarget(list, 0, 'roleKeys', 'name:A'),
            0,
            'roleKeys',
            'name:B',
        );
        expect(removeTarget(list, 0, 'roleKeys', 'name:A')[0].roleKeys).toEqual(
            ['name:B'],
        );
    });

    it('drops a deleted group from every stage', () => {
        const list = [
            { ...stage('a', 0), groupIds: ['g', 'h'] },
            { ...stage('b', 30), groupIds: ['g'] },
        ];

        expect(groupUsage(list, 'g')).toBe(2);

        const after = dropGroup(list, 'g');

        expect(groupUsage(after, 'g')).toBe(0);
        expect(after[0].groupIds).toEqual(['h']);
    });

    it('knows a stage that reaches nobody', () => {
        const target = {
            userIds: [],
            groupIds: ['g'],
            roleKeys: ['name:R'],
            includesOnCall: false,
        };
        const roles = [{ key: 'name:R', holderCount: 0 }];

        expect(reachesNobody(target, [{ id: 'g', members: [] }], roles)).toBe(
            true,
        );
        expect(reachesNobody(target, [{ id: 'g', members: [{}] }], roles)).toBe(
            false,
        );
        expect(
            reachesNobody(
                {
                    userIds: [],
                    groupIds: [],
                    roleKeys: ['x'],
                    includesOnCall: false,
                },
                [],
                [],
            ),
        ).toBe(true);
        expect(reachesNobody({ ...target, userIds: ['u'] }, [], [])).toBe(
            false,
        );
    });

    it('remembers a picked hit with its access warning without overwriting', () => {
        const info = rememberMember(
            {},
            {
                id: 'x',
                name: 'Xe',
                email: 'x@y',
                username: 'xe',
                lacksAccess: ['Console'],
            },
        );

        expect(info.x).toEqual({
            name: 'Xe',
            email: 'x@y',
            username: 'xe',
            lacksAccess: ['Console'],
        });
        expect(
            rememberMember(info, {
                id: 'x',
                name: 'New',
                email: 'n@y',
                lacksAccess: [],
            }).x.name,
        ).toBe('New');
    });
});

describe('memberError', () => {
    it('reads a per-person error under the stage', () => {
        const errors = { 'stages.1.userIds.0': 'The x must be a valid ULID.' };

        expect(memberError(errors, 1)).toBe('The x must be a valid ULID.');
        expect(memberError(errors, 0)).toBeUndefined();
    });

    it('lets the stage-level error win over a per-person one', () => {
        expect(
            memberError(
                { 'stages.0.userIds.0': 'person', 'stages.0.userIds': 'stage' },
                0,
            ),
        ).toBe('stage');
    });

    it('does not mistake stage 1 for stage 10', () => {
        expect(memberError({ 'stages.10.userIds.0': 'x' }, 1)).toBeUndefined();
    });
});

describe('stageError', () => {
    it('reads a per-entry error under groups and roles', () => {
        const errors = {
            'stages.1.groupIds.0': 'bad group',
            'stages.2.roleKeys.1': 'bad role',
        };

        expect(stageError(errors, 1, 'groupIds')).toBe('bad group');
        expect(stageError(errors, 2, 'roleKeys')).toBe('bad role');
        expect(stageError(errors, 1, 'roleKeys')).toBeUndefined();
        expect(
            stageError({ 'stages.10.groupIds.0': 'x' }, 1, 'groupIds'),
        ).toBeUndefined();
    });
});
