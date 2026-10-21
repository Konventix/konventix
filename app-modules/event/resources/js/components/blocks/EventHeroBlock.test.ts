// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const language = vi.hoisted(() => ({ value: 'en' }));

vi.mock('laravel-vue-i18n', () => ({
    getActiveLanguage: () => language.value,
}));

vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
}));

import { configureDateTime } from '@/lib/datetime';
import EventHeroBlock from './EventHeroBlock.vue';

/**
 * The event-hero block words the event's time itself (B1, ADR-0088): it used
 * to hand-roll `DD.MM.YYYY, HH:MM` out of the wall-clock string, which was
 * German for every reader and carried the zone's IANA name whether or not the
 * reader needed it.
 */
function mountHero(overrides: Record<string, unknown> = {}) {
    return mount(EventHeroBlock, {
        props: {
            found: true,
            name: 'SXLan 2026',
            startsAt: '2026-08-10T10:00:00+02:00',
            endsAt: '2026-08-12T18:00:00+02:00',
            timezone: 'Europe/Berlin',
            venueCity: 'Hamburg',
            slug: null,
            ...overrides,
        },
        global: { mocks: { $t: (key: string) => key } },
    });
}

const when = (text: string): string =>
    text.replace(/[   ]/g, ' ').replace(/\s+/g, ' ');

describe('EventHeroBlock', () => {
    beforeEach(() => {
        language.value = 'en';
        configureDateTime({
            timezone: 'Europe/Berlin',
            dateFormat: 'DD.MM.YYYY',
            timeFormat: '24h',
        });
    });

    afterEach(() => {
        configureDateTime({ timezone: null });
    });

    it('words the dates in the reader’s language, not the operator’s pattern', () => {
        expect(when(mountHero().text())).toContain(
            'Aug 10, 2026, 10:00 – Aug 12, 2026, 18:00',
        );

        language.value = 'de';

        expect(when(mountHero().text())).toContain(
            '10.08.2026, 10:00 – 12.08.2026, 18:00',
        );
    });

    it('names the event’s zone only to a reader whose own clock differs', () => {
        language.value = 'de';

        expect(mountHero().text()).not.toContain('MESZ');
        expect(mountHero().text()).not.toContain('Europe/Berlin');

        configureDateTime({ timezone: 'America/New_York' });

        expect(when(mountHero().text())).toContain(
            '10.08.2026, 10:00 – 12.08.2026, 18:00 (MESZ)',
        );
    });

    it('prints the organizer’s wall clock to a reader in another zone', () => {
        configureDateTime({ timezone: 'Asia/Tokyo' });

        // 10:00 in Hamburg is 17:00 in Tokyo; the hall's clock wins.
        expect(when(mountHero().text())).toContain('Aug 10, 2026, 10:00');
    });

    it('renders nothing for an event that was not found', () => {
        expect(mountHero({ found: false }).text()).toBe('');
    });
});
