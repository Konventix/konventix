// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ResponsiveImage from './ResponsiveImage.vue';

const srcset = '/media/a/thumb 480w, /media/a/w640 640w';

describe('ResponsiveImage', () => {
    it('is lazy and async by default', () => {
        const img = mount(ResponsiveImage, {
            props: { src: '/media/a', alt: 'x' },
        }).get('img');

        expect(img.attributes('loading')).toBe('lazy');
        expect(img.attributes('decoding')).toBe('async');
        expect(img.attributes('fetchpriority')).toBeUndefined();
    });

    it('fetches a priority image at high priority and never lazily', () => {
        const img = mount(ResponsiveImage, {
            props: { src: '/media/a', alt: 'x', priority: true },
        }).get('img');

        expect(img.attributes('loading')).toBe('eager');
        expect(img.attributes('fetchpriority')).toBe('high');
        expect(img.attributes('decoding')).toBeUndefined();
    });

    it('sets srcset with sizes, and omits both without variants', () => {
        const withSet = mount(ResponsiveImage, {
            props: { src: '/media/a', alt: 'x', srcset, sizes: '50vw' },
        }).get('img');
        expect(withSet.attributes('srcset')).toBe(srcset);
        expect(withSet.attributes('sizes')).toBe('50vw');

        const without = mount(ResponsiveImage, {
            props: { src: '/media/a', alt: 'x', srcset: null },
        }).get('img');
        expect(without.attributes('srcset')).toBeUndefined();
        expect(without.attributes('sizes')).toBeUndefined();
        expect(without.attributes('src')).toBe('/media/a');
    });

    it('reserves the box with width, height and aspect ratio, and passes classes on', () => {
        const img = mount(ResponsiveImage, {
            props: {
                src: '/media/a',
                alt: 'x',
                width: 640,
                height: 360,
                aspectRatio: '3 / 1',
            },
            attrs: { class: 'size-full' },
        }).get('img');

        expect(img.attributes('width')).toBe('640');
        expect(img.attributes('height')).toBe('360');
        expect(img.attributes('style')).toContain('aspect-ratio');
        expect(img.classes()).toContain('size-full');
    });
});
