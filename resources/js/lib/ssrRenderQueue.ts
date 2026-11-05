/**
 * One render at a time in the SSR process (#653, ADR-0049 amendment).
 *
 * The process serves every visitor, and module state survives between awaits.
 * Most visibly the translation plugin: `$t()` and `trans()` read one
 * process-wide instance that each render sets to its own language, so a
 * translated string inside a lazily loaded component could come out in the
 * language of whichever render started in the meantime. Queueing the renders
 * closes that for the plugin and for any module state nobody has noticed yet,
 * without touching the nearly 300 files that import `trans`.
 *
 * It costs next to nothing. Node runs JavaScript on one thread and a render is
 * almost all CPU, about 15 ms on a warm process, so overlapping renders never
 * ran side by side anyway. Only `/render` queues; `/health` still answers.
 */
export type RenderQueueOptions = {
    /**
     * A render still waiting after this long is dropped. The gateway has given
     * up on it by then and the page has shipped without SSR, so rendering it
     * would only make the next visitor wait. Keep it at `inertia.ssr.timeout`
     * (2 s by default): set lower it drops renders PHP would still have used.
     */
    giveUpAfterMs?: number;
    /** A render that never settles must not hold up every later one. */
    renderLimitMs?: number;
    now?: () => number;
};

export function oneRenderAtATime<Page, Result>(
    render: (page: Page) => Promise<Result>,
    {
        giveUpAfterMs = 2_000,
        renderLimitMs = 5_000,
        now = Date.now,
    }: RenderQueueOptions = {},
): (page: Page) => Promise<Result> {
    let previous: Promise<unknown> = Promise.resolve();

    return (page: Page): Promise<Result> => {
        const queuedAt = now();

        const turn = previous.then(() => {
            const waited = now() - queuedAt;

            if (waited > giveUpAfterMs) {
                throw new Error(
                    `SSR render dropped: it waited ${waited} ms in the queue, past the ${giveUpAfterMs} ms the gateway waits.`,
                );
            }

            return withinLimit(render(page), renderLimitMs);
        });

        // The next render waits for this one's end, not for its success.
        previous = turn.catch(() => undefined);

        return turn;
    };
}

function withinLimit<Result>(
    rendering: Promise<Result>,
    limitMs: number,
): Promise<Result> {
    let timer: ReturnType<typeof setTimeout> | undefined;

    const limit = new Promise<never>((_, reject) => {
        timer = setTimeout(
            () => reject(new Error(`SSR render took over ${limitMs} ms.`)),
            limitMs,
        );
    });

    return Promise.race([rendering, limit]).finally(() => clearTimeout(timer));
}
