import { describe, expect, it } from 'vitest';
import { logActor, logAnswers } from './logCells';
import type { LogRow } from './logCells';

function row(overrides: Partial<LogRow>): LogRow {
    return {
        id: '1',
        scannedAt: '2026-10-16T10:00:00+00:00',
        direction: 'in',
        result: 'accepted',
        reason: null,
        source: 'door',
        checkpointName: 'Haupteingang',
        deviceLabel: 'Gate A tablet',
        consoleUserName: null,
        consoleUserUsername: null,
        nameTag: 'Kim',
        holderName: 'Erika',
        holderUsername: null,
        ticketReference: 'AB12-CD34',
        answers: [],
        cancelledAt: null,
        cancelledByDeviceLabel: null,
        cancelledByNameTag: null,
        ...overrides,
    };
}

describe('log cells', () => {
    it('names the device and the name tag for a door row', () => {
        expect(logActor(row({}))).toBe('Gate A tablet · Kim');
        expect(logActor(row({ nameTag: null }))).toBe('Gate A tablet');
    });

    it('names the console user for a console row', () => {
        expect(
            logActor(
                row({
                    source: 'console',
                    deviceLabel: null,
                    nameTag: null,
                    consoleUserName: 'Admin Alex',
                    consoleUserUsername: null,
                }),
            ),
        ).toBe('Admin Alex');
    });

    it('lists the answered checks by label and marks event-wide ones', () => {
        const answers = [
            {
                key: 'student-id',
                outcome: 'confirmed' as const,
                source: 'type' as const,
                label: 'Student ID',
            },
            {
                key: 'wristband',
                outcome: 'refused' as const,
                source: 'event' as const,
                label: 'Wristband',
            },
        ];

        expect(logAnswers(row({ answers }))).toEqual([
            'Student ID: Confirmed',
            'Wristband *: Refused',
        ]);
    });

    it('names a removed check by its key', () => {
        const answers = [
            {
                key: 'wristband',
                outcome: 'refused' as const,
                source: 'event' as const,
                label: null,
            },
        ];

        expect(logAnswers(row({ answers }))).toEqual([
            'Removed check (wristband) *: Refused',
        ]);
    });
});
