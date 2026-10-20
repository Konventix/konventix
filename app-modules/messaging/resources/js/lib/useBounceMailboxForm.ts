import { blankFields } from './bounceMailbox';
import type { BounceMailboxFields } from './bounceMailbox';

/**
 * The brand edit page's bounce bits (#562 §8.3), kept out of `Edit.vue`
 * (D25): the initial form values from the page props, and the payload the
 * server gets — the mailbox only while the brand has its own SMTP and the
 * toggle is on (D10).
 */
type BounceSettings = {
    useBounceMailbox: boolean;
    bounce: BounceMailboxFields;
};

export function bounceFormDefaults(settings: BounceSettings): {
    useBounceMailbox: boolean;
    bounce: BounceMailboxFields;
} {
    return {
        useBounceMailbox: settings.useBounceMailbox,
        bounce: { ...settings.bounce },
    };
}

export function bouncePayload(data: {
    useCustomTransport: boolean;
    useBounceMailbox: boolean;
    bounce: BounceMailboxFields;
}): BounceMailboxFields | null {
    return data.useCustomTransport && data.useBounceMailbox
        ? blankFields(data.bounce)
        : null;
}
