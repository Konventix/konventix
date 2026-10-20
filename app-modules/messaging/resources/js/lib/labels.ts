import { trans } from 'laravel-vue-i18n';

/**
 * The words messaging prints for its enum values (ADR-0068). The raw values
 * (`in_app`, `suppressed`) are wire values, not text. Each label is looked
 * up when it is asked for, never at import time, because the catalog is
 * loaded after the modules are imported.
 *
 * An unknown value falls through unchanged — a case added on the server
 * shows up raw rather than as an empty badge.
 */
export function messageStatusLabel(status: string): string {
    const labels: Record<string, string> = {
        queued: trans('Queued'),
        held: trans('Held'),
        sent: trans('Sent'),
        failed: trans('Failed'),
        bounced: trans('Bounced'),
        suppressed: trans('Suppressed'),
        skipped: trans('Skipped'),
        withheld: trans('Withheld'),
    };

    return labels[status] ?? status;
}

/**
 * Why a message was refused rather than sent (#354) — `SendMessage`'s
 * refusal codes. An unknown code shows raw, like an unknown status.
 */
export function messageStatusReasonLabel(reason: string): string {
    const labels: Record<string, string> = {
        undeliverable_address: trans('Address can never receive mail'),
        suppressed_import: trans('Suppressed by an import'),
        preferences: trans('Opted out'),
        suppression_list: trans('On the suppression list'),
        mail_allowlist: trans('Not on the mail allowlist'),
        hard_bounce: trans('Hard bounce'),
        soft_bounce: trans('Soft bounce'),
    };

    return labels[reason] ?? reason;
}

export function channelLabel(channel: string): string {
    const labels: Record<string, string> = {
        mail: trans('Email'),
        in_app: trans('In-app'),
        push: trans('Push'),
    };

    return labels[channel] ?? channel;
}

/**
 * Why an address is on the suppression list (#562). Codes Konventix writes
 * itself get a label; anything else (a code entered by hand) shows raw.
 */
export function suppressionReasonLabel(reason: string): string {
    const labels: Record<string, string> = {
        hard_bounce: trans('Hard bounce'),
        soft_bounce_repeated: trans('Repeated soft bounces'),
    };

    return labels[reason] ?? reason;
}

/** A collected bounce's kind (#562): `hard` or `soft`. */
export function bounceKindLabel(kind: string): string {
    const labels: Record<string, string> = {
        hard: trans('Hard'),
        soft: trans('Soft'),
    };

    return labels[kind] ?? kind;
}

/** The state of the suppression a bounce caused or met: `live`, `lifted` or none. */
export function bounceSuppressionLabel(state: string | null): string {
    if (state === 'live') {
        return trans('Suppressed');
    }

    return state === 'lifted' ? trans('Lifted') : '—';
}
