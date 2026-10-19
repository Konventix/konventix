// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import AdminPageHeader from './AdminPageHeader.vue';

describe('AdminPageHeader', () => {
    it('wraps its actions instead of pushing the page wider', () => {
        const wrapper = mount(AdminPageHeader, {
            props: { title: 'Attendees' },
            slots: {
                default:
                    '<button>One</button><button>Two</button><button>Three</button>',
            },
        });

        const slotWrapper = wrapper.find('button').element.parentElement!;

        expect(slotWrapper.classList.contains('flex-wrap')).toBe(true);
        expect(slotWrapper.classList.contains('min-w-0')).toBe(true);
        expect(slotWrapper.classList.contains('shrink-0')).toBe(false);
    });

    it('breaks an unbroken title such as a ULID instead of clipping it', () => {
        const wrapper = mount(AdminPageHeader, {
            props: { title: 'Order 01J9ZZZZZZZZZZZZZZZZZZZZZZ' },
        });

        expect(wrapper.find('h1').classes()).toContain('wrap-anywhere');
    });
});
