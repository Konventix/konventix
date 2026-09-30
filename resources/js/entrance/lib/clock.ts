/**
 * The time of day on this device's own clock, in the device's locale.
 *
 * The door has no user timezone and cannot import the app's `@/lib/datetime`
 * (it would land in a chunk the door precache does not list), so it shows the
 * device's clock on purpose. `tests/Unit/DateTimeRenderingTest.php` allows
 * this one file to build an `Intl.DateTimeFormat`.
 */
export function clockOf(at: string): string {
    return new Intl.DateTimeFormat(undefined, {
        hour: '2-digit',
        minute: '2-digit',
    }).format(new Date(at));
}
