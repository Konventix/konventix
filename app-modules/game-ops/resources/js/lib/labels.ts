import { trans } from 'laravel-vue-i18n';
import type { BadgeVariants } from '@/components/ui/badge';

/**
 * Words and badge colours for the sessions console (spec §4.4, §4.5). The
 * values arrive as the enums' string values; an unknown value shows as
 * itself rather than as nothing. `trans()` only inside functions — never at
 * module top level (ADR-0068 trap).
 */
export function sessionStateLabel(state: string): string {
    const labels: Record<string, string> = {
        waiting: trans('Waiting'),
        provisioning: trans('Getting a server'),
        configuring: trans('Setting up'),
        live: trans('Live'),
        ended: trans('Ended'),
        cancelled: trans('Cancelled'),
        failed: trans('Needs the desk'),
    };

    return labels[state] ?? state;
}

export function sessionStateVariant(state: string): BadgeVariants['variant'] {
    if (state === 'failed') {
        return 'destructive';
    }

    if (state === 'live') {
        return 'default';
    }

    return state === 'ended' || state === 'cancelled' ? 'outline' : 'secondary';
}

export function failureReasonLabel(reason: string | null): string | null {
    if (reason === null) {
        return null;
    }

    const labels: Record<string, string> = {
        provisioning_failed: trans('No server could be leased'),
        configure_failed: trans('The match could not be set up'),
        missing_game_accounts: trans('Players without Steam linked'),
        lease_expired: trans('The server ran out of time'),
        server_lost: trans('The server was lost'),
        handler_lost: trans('TMT2 lost or stopped the match'),
    };

    return labels[reason] ?? reason;
}

export function deploymentStateLabel(state: string): string {
    const labels: Record<string, string> = {
        requested: trans('Requested'),
        allocating: trans('Allocating'),
        ready: trans('Ready'),
        in_use: trans('In use'),
        releasing: trans('Releasing'),
        released: trans('Released'),
        failed: trans('Failed'),
        expired: trans('Expired'),
    };

    return labels[state] ?? state;
}

export function providerLabel(provider: string | null): string {
    if (provider === null) {
        return '—';
    }

    if (provider === 'manual') {
        return trans('Manual server');
    }

    return provider === 'catalogue' ? trans('Catalogue server') : 'Spawnpoint';
}
