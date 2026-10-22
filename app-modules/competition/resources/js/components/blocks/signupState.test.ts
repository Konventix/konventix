import { describe, expect, it } from 'vitest';
import {
    signupCallToAction,
    signupIsRunning,
    signupStateLabel,
    signupStateTone,
} from './signupState';

type State = Konventix.Competition.Enums.SignupState;

const states: State[] = [
    'upcoming',
    'open',
    'full',
    'closed',
    'running',
    'finished',
    'cancelled',
];

describe('signupState', () => {
    it('names every state and never offers a waiting list', () => {
        const labels = states.map((state) => signupStateLabel(state));

        expect(labels).toEqual([
            'Signup not open yet',
            'Signup open',
            'Full',
            'Signup closed',
            'Running',
            'Finished',
            'Called off',
        ]);
        expect(labels.join(' ').toLowerCase()).not.toContain('wait');
    });

    it('passes a state the server added on through as itself', () => {
        expect(signupStateLabel('suspended' as State)).toBe('suspended');
    });

    it('invites a signup only while a person can sign up', () => {
        for (const state of states) {
            expect(signupCallToAction(state)).toBe(
                state === 'open'
                    ? 'Sign up for this tournament'
                    : 'To the tournament',
            );
        }
    });

    it('treats open and full as the states a close can still arrive in', () => {
        expect(states.filter((state) => signupIsRunning(state))).toEqual([
            'open',
            'full',
        ]);
    });

    it('colours a state with a semantic token, never a palette value', () => {
        for (const state of states) {
            expect(signupStateTone(state)).toMatch(
                /^text-(success|warning|danger|text-muted)$/,
            );
        }

        expect(signupStateTone('cancelled')).toBe('text-danger');
    });
});
