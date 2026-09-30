/**
 * Runs `run` one at a time. A call made while a run is in flight does not
 * start a second one: it marks a rerun (with its own argument, the latest
 * wins) and shares the in-flight promise, which settles after the rerun too.
 * A rejection ends the loop and reaches everyone waiting on it.
 */
export function createSerial<A>(
    run: (arg: A) => Promise<void>,
): (arg: A) => Promise<void> {
    let inFlight: Promise<void> | null = null;
    let rerun = false;
    let latest: A;

    return (arg) => {
        latest = arg;

        if (inFlight !== null) {
            rerun = true;

            return inFlight;
        }

        inFlight = (async () => {
            try {
                do {
                    rerun = false;
                    await run(latest);
                } while (rerun);
            } finally {
                inFlight = null;
                rerun = false;
            }
        })();

        return inFlight;
    };
}
