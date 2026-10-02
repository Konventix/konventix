import { describe, expect, it } from 'vitest';
import { linkify } from './linkify';

describe('linkify', () => {
    it('turns http(s) URLs into links and keeps trailing punctuation as text', () => {
        expect(linkify('See https://example.org/a?b=1. Nice!')).toEqual([
            { kind: 'text', text: 'See ' },
            {
                kind: 'link',
                text: 'https://example.org/a?b=1',
                href: 'https://example.org/a?b=1',
            },
            { kind: 'text', text: '. Nice!' },
        ]);
    });

    it('never links javascript:, data: or bare words', () => {
        expect(
            linkify('javascript:alert(1) data:text/html,x www.example.org'),
        ).toEqual([
            {
                kind: 'text',
                text: 'javascript:alert(1) data:text/html,x www.example.org',
            },
        ]);
    });

    it('keeps a closing parenthesis that belongs to the text', () => {
        expect(linkify('(https://example.org/x)')).toEqual([
            { kind: 'text', text: '(' },
            {
                kind: 'link',
                text: 'https://example.org/x',
                href: 'https://example.org/x',
            },
            { kind: 'text', text: ')' },
        ]);
    });
});
