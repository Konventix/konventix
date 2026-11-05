import { describe, expect, it } from 'vitest';
import {
    daysUntilStart,
    nameMatches,
    planTransition,
} from './transitionConfirm';
import type { TransitionEvent } from './transitionConfirm';

/** SX31 starts on Nov 20 at 18:00 Berlin time; "now" is 15 days before. */
const event: TransitionEvent = {
    name: 'SX31',
    startsAt: '2026-11-20T18:00:00+01:00',
    endsAt: '2026-11-22T13:00:00+01:00',
    timezone: 'Europe/Berlin',
};
const fifteenDaysBefore = new Date('2026-11-05T17:00:00Z');

describe('planTransition', () => {
    it('opens a dialog naming the event for every transition', () => {
        for (const transition of [
            'announce',
            'publish',
            'unpublish',
            'start',
            'undo-start',
            'conclude',
            'cancel',
            'archive',
        ]) {
            const plan = planTransition(transition, event, fifteenDaysBefore);

            expect(plan.title, transition).toContain('SX31');
            expect(plan.consequences.length, transition).toBeGreaterThan(0);
        }
    });

    it('requires the typed name for exactly conclude, cancel and archive', () => {
        const typed = [
            'announce',
            'publish',
            'unpublish',
            'start',
            'undo-start',
            'conclude',
            'cancel',
            'archive',
        ].filter(
            (t) => planTransition(t, event, fifteenDaysBefore).requireName,
        );

        expect(typed).toEqual(['conclude', 'cancel', 'archive']);
    });

    it('asks for a reason code on cancel only', () => {
        const asking = ['start', 'conclude', 'cancel', 'archive'].filter(
            (t) => planTransition(t, event, fifteenDaysBefore).askReason,
        );

        expect(asking).toEqual(['cancel']);
    });

    it('says that none of the transitions sends a mail, except where it stays silent about it', () => {
        // Cancel says so differently (and tells the operator to inform the attendees).
        for (const transition of [
            'announce',
            'publish',
            'unpublish',
            'start',
            'undo-start',
            'conclude',
            'cancel',
            'archive',
        ]) {
            expect(
                planTransition(
                    transition,
                    event,
                    fifteenDaysBefore,
                ).consequences.join(' '),
                transition,
            ).toMatch(/no mail is sent/i);
        }
    });

    it('warns on start when the event is more than a day away, naming the date on its own clock', () => {
        const plan = planTransition('start', event, fifteenDaysBefore);

        expect(plan.warning).toContain('SX31 starts on');
        expect(plan.warning).toContain('November 20');
        expect(plan.warning).toContain('in 15 days');
    });

    it('does not warn on start within a day of the start, or after it', () => {
        expect(
            planTransition('start', event, new Date('2026-11-19T20:00:00Z'))
                .warning,
        ).toBeNull();
        expect(
            planTransition('start', event, new Date('2026-11-20T19:00:00Z'))
                .warning,
        ).toBeNull();
    });

    it('never warns on any other transition', () => {
        expect(
            planTransition('undo-start', event, fifteenDaysBefore).warning,
        ).toBeNull();
        expect(
            planTransition('publish', event, fifteenDaysBefore).warning,
        ).toBeNull();
    });
});

describe('daysUntilStart', () => {
    it('counts calendar days on the event clock, not the viewer clock', () => {
        // 23:30 on Nov 18 in Berlin is already Nov 19 in Tokyo, but it is the
        // event's own date that counts.
        expect(daysUntilStart(event, new Date('2026-11-18T22:30:00Z'))).toBe(2);
    });

    it('is null at exactly a day away or less', () => {
        expect(
            daysUntilStart(event, new Date('2026-11-19T17:00:00Z')),
        ).toBeNull();
        expect(daysUntilStart(event, new Date('2026-11-19T16:59:00Z'))).toBe(1);
    });
});

describe('nameMatches', () => {
    it('ignores case and surrounding spaces', () => {
        expect(nameMatches('  sx31 ', 'SX31')).toBe(true);
        expect(nameMatches('SX31', ' sx31')).toBe(true);
    });

    it('refuses anything else, and an empty name', () => {
        expect(nameMatches('SX3', 'SX31')).toBe(false);
        expect(nameMatches('SX 31', 'SX31')).toBe(false);
        expect(nameMatches('', '')).toBe(false);
    });
});
