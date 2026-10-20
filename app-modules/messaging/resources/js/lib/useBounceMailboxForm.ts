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

/** The bounce-related page props of `Edit.vue`, added to its own. */
export type BounceSettingsProps = {
    settings: BounceSettings & { hasBounceImapPassword: boolean };
    operatorMailboxConfigured: boolean;
    recentBounces: Konventix.Messaging.Data.MailBounceRowData[] | null;
    canOpenSuppressionList: boolean;
    allowUnencrypted: boolean;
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
