import { describe, expect, it } from 'vitest';
import { deskLinks } from './deskNavigation';

const routes = Object.fromEntries(
    [
        'edit',
        'hub',
        'agenda',
        'staffing',
        'sponsors',
        'shoutbox',
        'attendees',
        'entrance',
        'pos',
    ].map((k) => [k, (id: string) => ({ url: `/${k}/${id}` })]),
);
const base = { eventId: 'e1', routes, labels: {}, icons: {} };

describe('deskLinks', () => {
    it('always offers edit and live hub', () => {
        const keys = deskLinks({
            ...base,
            modules: {},
            can: {
                attendees: false,
                entrance: false,
                pos: false,
                sponsors: false,
            },
        }).map((l) => l.key);

        expect(keys).toEqual(['edit', 'hub']);
    });

    it('follows module switches and capabilities', () => {
        const keys = deskLinks({
            ...base,
            modules: {
                agenda: true,
                staffing: true,
                sponsoring: true,
                community: false,
            },
            can: {
                attendees: true,
                entrance: true,
                pos: false,
                sponsors: false,
            },
        }).map((l) => l.key);

        expect(keys).toEqual([
            'edit',
            'hub',
            'agenda',
            'staffing',
            'attendees',
            'entrance',
        ]);
    });

    it('offers every area in the desk order and builds its href', () => {
        const links = deskLinks({
            ...base,
            modules: {
                agenda: true,
                staffing: true,
                sponsoring: true,
                community: true,
            },
            can: { attendees: true, entrance: true, pos: true, sponsors: true },
        });

        expect(links.map((l) => l.key)).toEqual([
            'edit',
            'hub',
            'agenda',
            'staffing',
            'sponsors',
            'shoutbox',
            'attendees',
            'entrance',
            'pos',
        ]);
        expect(links[2].href).toBe('/agenda/e1');
    });

    it('needs the sponsoring module and the capability for sponsors', () => {
        const keys = deskLinks({
            ...base,
            modules: { sponsoring: false },
            can: {
                attendees: false,
                entrance: false,
                pos: false,
                sponsors: true,
            },
        }).map((l) => l.key);

        expect(keys).not.toContain('sponsors');
    });

    it('shows the cash desk only to an account that may book payments', () => {
        const input = {
            ...base,
            modules: {},
            can: {
                attendees: true,
                entrance: true,
                pos: false,
                sponsors: false,
            },
        };

        expect(deskLinks(input).map((l) => l.key)).not.toContain('pos');
        expect(
            deskLinks({ ...input, can: { ...input.can, pos: true } }).map(
                (l) => l.key,
            ),
        ).toContain('pos');
    });
});
