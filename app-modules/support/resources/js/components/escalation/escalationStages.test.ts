import { describe, expect, it } from 'vitest';
import {
    addStage,
    memberError,
    moveStage,
    normaliseStages,
    rememberMember,
    removeMember,
    toPayload,
} from './escalationStages';
import type { StageDraft } from './escalationStages';

const stage = (
    key: string,
    delay: number,
    users: string[] = ['u'],
): StageDraft => ({
    key,
    delayMinutes: delay,
    pauseAtNight: true,
    userIds: users,
});

describe('escalationStages', () => {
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

    it('builds the payload without client keys', () => {
        expect(toPayload([stage('a', 0)])).toEqual({
            stages: [{ delayMinutes: 0, pauseAtNight: true, userIds: ['u'] }],
        });
    });

    it('remembers a picked hit with its access warning without overwriting', () => {
        const info = rememberMember(
            {},
            { id: 'x', name: 'Xe', email: 'x@y', lacksAccess: ['Console'] },
        );

        expect(info.x).toEqual({
            name: 'Xe',
            email: 'x@y',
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
