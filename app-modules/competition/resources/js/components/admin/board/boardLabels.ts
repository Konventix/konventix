import { trans } from 'laravel-vue-i18n';

/**
 * How the board names and colours things (board design §7.2): the slack chip
 * as `+1:42` / `−0:18` on the four states' tokens, and the blocking ramp from
 * a neutral token through warning to danger (ADR-0008 — never palette
 * values). Labels are looked up per call (ADR-0068).
 */
export function slackChip(minutes: number): string {
    const sign = minutes < 0 ? '−' : '+';
    const total = Math.abs(minutes);

    return `${sign}${Math.floor(total / 60)}:${String(total % 60).padStart(2, '0')}`;
}

export function slackClass(state: string | null): string {
    switch (state) {
        case 'ahead':
            return 'bg-success text-success-contrast';
        case 'behind':
            return 'bg-warning text-warning-contrast';
        case 'critical':
            return 'bg-danger text-danger-contrast';
        default:
            return 'bg-surface-muted text-text';
    }
}

export function blockingClass(share: number): string {
    if (share >= 0.5) {
        return 'bg-danger';
    }

    return share >= 0.25 ? 'bg-warning' : 'bg-surface-muted';
}

export function statusLabel(status: string): string {
    const labels: Record<string, string> = {
        not_started: trans('Not started'),
        running: trans('Running'),
        stalled: trans('Stalled'),
        done: trans('Done'),
    };

    return labels[status] ?? status;
}

/**
 * The signup window of one board row in a line (#789): both ends, one end
 * ("from" / "until") or, with neither, that nobody set a bound. `format`
 * renders an instant on the event's clock.
 */
export function signupWindowLabel(
    opensAt: string | null,
    closesAt: string | null,
    format: (instant: string) => string,
): string {
    if (opensAt && closesAt) {
        return trans('Signup :from – :to', {
            from: format(opensAt),
            to: format(closesAt),
        });
    }

    if (opensAt) {
        return trans('Signup from :from', { from: format(opensAt) });
    }

    if (closesAt) {
        return trans('Signup until :to', { to: format(closesAt) });
    }

    return trans('Signup has no time window');
}
