import { trans } from 'laravel-vue-i18n';

/**
 * The desk's moderation URLs for one room (Community's console routes
 * `admin.rooms.*`, Task 5.6). A plain type file so `RoomWall`,
 * `RoomLineModeration` and `RoomLockToggle` share it without importing a
 * `.vue` file's types.
 */
export type RoomDeskActions = {
    remove: (messageId: string) => string;
    mute: (userId: string) => string;
    lock: string;
    unlock: string;
};

/** What a refused console call answers with: Laravel's validation or business refusal. */
type Refusal = {
    message?: string;
    errors?: Record<string, string[] | undefined>;
};

/**
 * The sentence under a desk form after a refusal: the first field error,
 * else the message, else a plain "did not work" — a failed moderation action
 * is never silent. (`trans()` is called here, never at module level.)
 */
export async function refusalOf(response: Response): Promise<string> {
    const body = ((await response.json().catch(() => null)) ?? {}) as Refusal;

    return (
        Object.values(body.errors ?? {})[0]?.[0] ??
        body.message ??
        trans('That did not work. Try again.')
    );
}

/** The request itself failed: no answer to read a refusal from. */
export function unreachable(): string {
    return trans('The server could not be reached. Try again.');
}
