import { describe, expect, it } from 'vitest';
import {
    bounceDomainMismatch,
    blankFields,
    bounceErrors,
    localPart,
    BOUNCE_FIELDS,
    verpTooLong,
} from './bounceMailbox';

describe('bounceMailbox', () => {
    it('names the eight bounce fields once', () => {
        expect(BOUNCE_FIELDS).toEqual([
            'address',
            'verp',
            'imapHost',
            'imapPort',
            'imapEncryption',
            'imapUsername',
            'imapPassword',
            'imapFolder',
        ]);
    });

    it('reads the local part', () => {
        expect(localPart('bounces@example.org')).toBe('bounces');
        expect(localPart(null)).toBe('');
        expect(localPart('no-at-sign')).toBe('');
    });

    it('flags a VERP base local part over 26 characters, and only with VERP on', () => {
        const long = `${'a'.repeat(27)}@example.org`;

        expect(verpTooLong(long, true)).toBe(true);
        expect(verpTooLong(long, null)).toBe(true);
        expect(verpTooLong(long, false)).toBe(false);
        expect(verpTooLong(`${'a'.repeat(26)}@example.org`, true)).toBe(false);
    });

    it('warns when the bounce domain is neither the sender domain nor below it', () => {
        expect(
            bounceDomainMismatch('bounces@sxlan.example', 'crew@SXLan.example'),
        ).toBe(false);
        expect(
            bounceDomainMismatch(
                'bounces@mail.sxlan.example',
                'crew@sxlan.example',
            ),
        ).toBe(false);
        expect(
            bounceDomainMismatch(
                'bounces@konventix.example',
                'crew@sxlan.example',
            ),
        ).toBe(true);
        expect(
            bounceDomainMismatch(
                'bounces@evilsxlan.example',
                'crew@sxlan.example',
            ),
        ).toBe(true);
        expect(bounceDomainMismatch(null, 'crew@sxlan.example')).toBe(false);
    });

    it('picks the bounce errors out of a form, without the prefix', () => {
        expect(
            bounceErrors(
                {
                    fromName: 'x',
                    'bounce.address': 'bad',
                    'bounce.imapPassword': 'again',
                },
                'bounce.',
            ),
        ).toEqual({ address: 'bad', imapPassword: 'again' });
    });
});

describe('blankFields', () => {
    const base = {
        address: 'b@x.example',
        verp: true,
        imapHost: 'imap.x.example',
        imapPort: '993' as number | string | null,
        imapEncryption: 'ssl',
        imapUsername: 'u',
        imapPassword: '' as string | null,
        imapFolder: '',
    };

    it('turns cleared inputs into null and the port into a number', () => {
        expect(blankFields(base)).toEqual({
            ...base,
            imapPort: 993,
            imapPassword: null,
            imapFolder: null,
        });
        expect(blankFields({ ...base, imapPort: '' }).imapPort).toBeNull();
    });
});
