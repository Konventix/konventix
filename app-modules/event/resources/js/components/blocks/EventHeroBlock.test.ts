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
        global: {
            mocks: {
                $t: (key: string, values: Record<string, string> = {}) =>
                    Object.entries(values).reduce(
                        (text, [name, replacement]) =>
                            text.replace(`:${name}`, replacement),
                        key,
                    ),
            },
        },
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

    describe('capacity bar (D-EVT-16)', () => {
        const bar = (wrapper: ReturnType<typeof mountHero>) =>
            wrapper.find('[role="progressbar"]');

        it('draws no bar for a block without the switch', () => {
            expect(bar(mountHero()).exists()).toBe(false);
            expect(bar(mountHero({ capacityPercent: null })).exists()).toBe(
                false,
            );
            expect(mountHero().text()).not.toContain('seats taken');
        });

        it('draws an accessible bar named by its visible label', () => {
            const wrapper = mountHero({ capacityPercent: 73 });
            const progress = bar(wrapper);
            const label = wrapper.find(
                '[data-test="event-hero-capacity-label"]',
            );

            expect(progress.exists()).toBe(true);
            expect(progress.attributes('aria-valuenow')).toBe('73');
            expect(progress.attributes('aria-valuemin')).toBe('0');
            expect(progress.attributes('aria-valuemax')).toBe('100');
            expect(label.text()).toBe('73% of seats taken');
            expect(progress.attributes('aria-labelledby')).toBe(
                label.attributes('id'),
            );
            // The drawing is decoration: the label carries the number.
            expect(progress.find('svg').attributes('aria-hidden')).toBe('true');
            expect(
                wrapper
                    .find('[data-test="event-hero-capacity-fill"]')
                    .attributes('width'),
            ).toBe('73');
        });

        it('shows an empty and a full bar at the ends of the scale', () => {
            const empty = mountHero({ capacityPercent: 0 });
            const full = mountHero({ capacityPercent: 100 });

            expect(bar(empty).attributes('aria-valuenow')).toBe('0');
            expect(
                empty
                    .find('[data-test="event-hero-capacity-fill"]')
                    .attributes('width'),
            ).toBe('0');
            expect(bar(full).attributes('aria-valuenow')).toBe('100');
            expect(full.text()).toContain('100% of seats taken');
        });

        it('keeps the value on the scale whatever arrives', () => {
            expect(
                bar(mountHero({ capacityPercent: 140 })).attributes(
                    'aria-valuenow',
                ),
            ).toBe('100');
            expect(
                bar(mountHero({ capacityPercent: -4 })).attributes(
                    'aria-valuenow',
                ),
            ).toBe('0');
        });

        it('draws on the scrim over a banner and on the card without one', () => {
            const plain = mountHero({ capacityPercent: 40 });
            const banner = mountHero({
                capacityPercent: 40,
                bannerUrl: '/media/hall.jpg',
                bannerAlt: 'The hall',
            });
            const fill = (wrapper: ReturnType<typeof mountHero>) =>
                wrapper
                    .find('[data-test="event-hero-capacity-fill"]')
                    .classes();

            expect(bar(plain).exists()).toBe(true);
            expect(bar(banner).exists()).toBe(true);
            expect(fill(plain)).toContain('fill-chart-1');
            expect(fill(banner)).toContain('fill-on-scrim');
            expect(fill(banner)).not.toContain('fill-chart-1');
        });

        it('draws no bar for an event that was not found', () => {
            expect(
                bar(mountHero({ found: false, capacityPercent: 50 })).exists(),
            ).toBe(false);
        });
    });
});
