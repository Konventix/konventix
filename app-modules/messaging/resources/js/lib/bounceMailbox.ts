/**
 * The bounce mailbox form (#562 §8.3), shared by the brand edit page and the
 * operator page. Field names are `BounceMailboxFormData`'s.
 */
export type BounceMailboxFields = {
    address: string | null;
    verp: boolean | null;
    imapHost: string | null;
    imapPort: number | string | null;
    imapEncryption: string | null;
    imapUsername: string | null;
    imapPassword: string | null;
    imapFolder: string | null;
};

/** The eight bounce fields, in form order (the Tasks 13/14 pages import this). */
export const BOUNCE_FIELDS = [
    'address',
    'verp',
    'imapHost',
    'imapPort',
    'imapEncryption',
    'imapUsername',
    'imapPassword',
    'imapFolder',
] as const satisfies readonly (keyof BounceMailboxFields)[];

export type SettingSourceValue = 'database' | 'environment' | 'none';

/** 64 characters of local part, minus `+` and the 37-character token. */
export const VERP_MAX_LOCAL_PART = 26;

export function localPart(address: string | null): string {
    const at = (address ?? '').lastIndexOf('@');

    return at <= 0 ? '' : (address ?? '').slice(0, at);
}

export function domainOf(address: string | null): string {
    const at = (address ?? '').lastIndexOf('@');

    return at < 0
        ? ''
        : (address ?? '')
              .slice(at + 1)
              .trim()
              .toLowerCase();
}

/** VERP on (or left to the default, which is on) and a base local part too long for the token. */
export function verpTooLong(
    address: string | null,
    verp: boolean | null,
): boolean {
    return verp !== false && localPart(address).length > VERP_MAX_LOCAL_PART;
}

/**
 * DMARC alignment through SPF holds only when the envelope domain is the
 * From domain or a subdomain of it; otherwise only DKIM saves it (§8.3).
 */
export function bounceDomainMismatch(
    bounceAddress: string | null,
    fromAddress: string | null,
): boolean {
    const bounce = domainOf(bounceAddress);
    const from = domainOf(fromAddress);

    if (bounce === '' || from === '') {
        return false;
    }

    return bounce !== from && !bounce.endsWith(`.${from}`);
}

/** The form errors for the bounce fields, keyed without `prefix` (`bounce.` on the brand page, none on the operator page). */
export function bounceErrors(
    errors: Record<string, string | undefined>,
    prefix: string,
): Partial<Record<keyof BounceMailboxFields, string>> {
    const picked: Partial<Record<keyof BounceMailboxFields, string>> = {};

    for (const field of BOUNCE_FIELDS) {
        const message = errors[`${prefix}${field}`];

        if (message !== undefined) {
            picked[field] = message;
        }
    }

    return picked;
}

/**
 * The bounce fields as the server expects them (the one "blank → null"
 * helper of the bounce forms): a cleared input reads as `''`, which means
 * "keep the stored value / use the default", and the port is a number.
 * A blank password stays null so the stored one is kept (D11).
 */
export function blankFields(fields: BounceMailboxFields): BounceMailboxFields {
    const blank = (value: string | null): string | null =>
        value === '' ? null : value;
    const port = fields.imapPort === '' ? null : fields.imapPort;

    return {
        address: blank(fields.address),
        verp: fields.verp,
        imapHost: blank(fields.imapHost),
        imapPort: port === null ? null : Number(port),
        imapEncryption: blank(fields.imapEncryption),
        imapUsername: blank(fields.imapUsername),
        imapPassword: blank(fields.imapPassword),
        imapFolder: blank(fields.imapFolder),
    };
}
