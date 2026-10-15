// @vitest-environment jsdom
import { renderToString } from '@vue/server-renderer';
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { createSSRApp } from 'vue';

vi.mock('laravel-vue-i18n', () => ({ trans: (key: string) => key }));

import FaqCategorySection from './FaqCategorySection.vue';

const category = {
    id: 'c1',
    slug: 'tickets',
    title: 'Tickets',
    description: null,
    entries: [
        {
            id: 'e1',
            slug: 'parkplaetze',
            question: 'Gibt es Parkplaetze?',
            answerHtml: '<p>Ja, <strong>100</strong></p>',
            visibility: 'public',
        },
        {
            id: 'e2',
            slug: 'intern',
            question: 'Nur fuer Mitglieder',
            answerHtml: '<p>Geheim</p>',
            visibility: 'members',
        },
    ],
};

describe('FaqCategorySection', () => {
    it('server-renders anchors and closed answers without JavaScript', async () => {
        const html = await renderToString(
            createSSRApp(FaqCategorySection, { category, openSlug: null }),
        );

        expect(html).toContain('id="tickets"');
        expect(html).toContain('id="parkplaetze"');
        expect(html).toContain('<strong>100</strong>');
        expect(html).not.toMatch(/<details[^>]*\sopen/);
    });

    it('opens the entry named by the hash', () => {
        const wrapper = mount(FaqCategorySection, {
            props: { category, openSlug: 'parkplaetze' },
        });

        expect(
            wrapper.find('details#parkplaetze').attributes('open'),
        ).toBeDefined();
        expect(
            wrapper.find('details#intern').attributes('open'),
        ).toBeUndefined();
    });

    it('asks to copy the link of an entry', async () => {
        const wrapper = mount(FaqCategorySection, {
            props: { category, openSlug: null },
        });

        await wrapper.find('details#parkplaetze button').trigger('click');

        expect(wrapper.emitted('copy')).toEqual([['parkplaetze']]);
    });
});
