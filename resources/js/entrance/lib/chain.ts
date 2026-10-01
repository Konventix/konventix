/**
 * Runs tasks strictly one after another: a task queued while another is in
 * flight waits for it instead of overlapping (the door's camera must never
 * hold two streams). A failing task does not stop the ones behind it.
 */
export function createChain(): (task: () => Promise<void>) => Promise<void> {
    let tail: Promise<void> = Promise.resolve();

    return (task) => {
        const next = tail.then(task, task);

        tail = next.then(
            () => undefined,
            () => undefined,
        );

        return next;
    };
}
