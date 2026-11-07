import { trans } from 'laravel-vue-i18n';

/** How long a door app may sit idle before its PIN lock closes; 0 = never. */
export function idleLabel(minutes: number): string {
    return minutes === 0
        ? trans('Never')
        : trans(':count minute(s)', { count: String(minutes) });
}
