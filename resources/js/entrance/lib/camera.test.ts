import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    DEDUPE_MS,
    POLL_MS,
    createDeduper,
    cameraFailure,
    createDetector,
    decoderKind,
    startScanner,
} from './camera';

function nativeScope(formats: string[] | Error) {
    class Native {
        static getSupportedFormats = vi.fn(async () => {
            if (formats instanceof Error) {
                throw formats;
            }

            return formats;
        });
        detect = vi.fn(async () => []);
    }

    return { BarcodeDetector: Native as never };
}

describe('decoderKind', () => {
    it('is native when the browser detects qr_code', async () => {
        expect(await decoderKind(nativeScope(['qr_code', 'ean_13']))).toBe(
            'native',
        );
    });

    it('falls back when the native API lacks qr_code (some desktop builds)', async () => {
        expect(await decoderKind(nativeScope(['ean_13']))).toBe('fallback');
    });

    it('falls back when getSupportedFormats throws', async () => {
        expect(await decoderKind(nativeScope(new Error('nope')))).toBe(
            'fallback',
        );
    });

    it('falls back when there is no BarcodeDetector at all (iOS)', async () => {
        expect(await decoderKind({})).toBe('fallback');
    });
});

describe('createDetector', () => {
    it('uses the native class and never loads the fallback', async () => {
        const load = vi.fn();

        const scope = nativeScope(['qr_code']);

        const detector = await createDetector(scope, load);

        expect(detector).toBeInstanceOf(scope.BarcodeDetector);
        expect(load).not.toHaveBeenCalled();
    });

    it('loads the fallback once when native is missing, asking for qr_code only', async () => {
        const constructed: unknown[] = [];
        class Fallback {
            constructor(options: unknown) {
                constructed.push(options);
            }
            detect = vi.fn(async () => []);
        }
        const load = vi.fn(async () => Fallback as never);

        await createDetector({}, load);

        expect(load).toHaveBeenCalledTimes(1);
        expect(constructed).toEqual([{ formats: ['qr_code'] }]);
    });
});

describe('createDeduper', () => {
    it('ignores the same code inside the window and accepts a different one', () => {
        let clock = 0;
        const deduper = createDeduper(DEDUPE_MS, () => clock);

        expect(deduper.accept('A')).toBe(true);
        clock = 1000;
        expect(deduper.accept('A')).toBe(false);
        expect(deduper.accept('B')).toBe(true);
    });

    it('measures from the last sighting, so a code held in view stays ignored', () => {
        let clock = 0;
        const deduper = createDeduper(3000, () => clock);

        deduper.accept('A'); // t=0
        clock = 2500;
        expect(deduper.accept('A')).toBe(false); // sighting refreshes to 2500
        clock = 5000; // 2500 ms after the last sighting, inside the window
        expect(deduper.accept('A')).toBe(false);
        clock = 8001; // 3001 ms after the sighting at 5000
        expect(deduper.accept('A')).toBe(true);
    });

    it('touch() refreshes the same code but never opens the gate for a new one', () => {
        let clock = 0;
        const deduper = createDeduper(3000, () => clock);

        deduper.accept('A');
        clock = 2000;
        deduper.touch('B'); // different code: ignored entirely
        deduper.touch('A'); // same code: refreshed to 2000
        clock = 4500; // 2500 after the refresh
        expect(deduper.accept('A')).toBe(false);
    });
});

describe('cameraFailure', () => {
    const named = (name: string) => Object.assign(new Error(name), { name });

    it('maps a refusal to denied', () => {
        expect(cameraFailure(named('NotAllowedError'))).toBe('denied');
        expect(cameraFailure(named('SecurityError'))).toBe('denied');
    });

    it('maps everything else to unavailable', () => {
        for (const name of [
            'NotFoundError',
            'NotReadableError',
            'OverconstrainedError',
            'TypeError',
        ]) {
            expect(cameraFailure(named(name))).toBe('unavailable');
        }

        expect(cameraFailure('weird')).toBe('unavailable');
        expect(cameraFailure(undefined)).toBe('unavailable');
    });
});

describe('startScanner', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    function harness(sightings: Array<string | null>, torch = true) {
        let i = 0;
        let clock = 0;
        const detector = {
            detect: vi.fn(async () => {
                const code = sightings[Math.min(i++, sightings.length - 1)];

                return code === null ? [] : [{ rawValue: code }];
            }),
        };
        const track = {
            getCapabilities: () => (torch ? { torch: true } : {}),
            applyConstraints: vi.fn(async () => undefined),
            stop: vi.fn(),
        };
        const stream = {
            getVideoTracks: () => [track],
            getTracks: () => [track],
        };
        const mediaDevices = { getUserMedia: vi.fn(async () => stream) };
        const video = {
            srcObject: null as unknown,
            play: vi.fn(async () => undefined),
            readyState: 4,
        };

        return {
            detector,
            track,
            mediaDevices,
            video,
            setClock: (ms: number) => (clock = ms),
            deps: { detector, mediaDevices, now: () => clock },
        };
    }

    const tick = (n = 1) => vi.advanceTimersByTimeAsync(POLL_MS * n);

    it('asks for the rear camera', async () => {
        const h = harness(['A']);

        await startScanner(h.video as never, vi.fn(), h.deps as never);

        expect(h.mediaDevices.getUserMedia).toHaveBeenCalledWith({
            video: {
                facingMode: { ideal: 'environment' },
                width: { ideal: 1280 },
            },
            audio: false,
        });
        expect(h.video.play).toHaveBeenCalled();
    });

    it('emits a code once and pauses itself', async () => {
        const h = harness(['A', 'A', 'A']);
        const onCode = vi.fn();

        await startScanner(h.video as never, onCode, h.deps as never);
        await tick(3);

        expect(onCode).toHaveBeenCalledTimes(1);
        expect(onCode).toHaveBeenCalledWith('A');
    });

    it('does not re-emit a code still in view after resume() within the window', async () => {
        const h = harness(['A']); // A stays in view forever
        const onCode = vi.fn();
        const scanner = await startScanner(
            h.video as never,
            onCode,
            h.deps as never,
        );

        await tick(); // emits at t=0, paused
        h.setClock(2900);
        await tick(); // paused: touches only
        h.setClock(3500);
        scanner.resume();
        await tick(); // 600 ms after the last sighting: ignored

        expect(onCode).toHaveBeenCalledTimes(1);
    });

    it('emits the same code again once it has left the frame for the whole window', async () => {
        const h = harness(['A', null, 'A']);
        const onCode = vi.fn();
        const scanner = await startScanner(
            h.video as never,
            onCode,
            h.deps as never,
        );

        await tick(); // A at t=0
        scanner.resume();
        h.setClock(100);
        await tick(); // nothing in view
        h.setClock(DEDUPE_MS + 500);
        await tick(); // A again, 3400 ms after the only sighting

        expect(onCode).toHaveBeenCalledTimes(2);
    });

    it('reports a torch only when the track has the capability, and applies the constraint', async () => {
        const withTorch = harness(['A'], true);
        const scanner = await startScanner(
            withTorch.video as never,
            vi.fn(),
            withTorch.deps as never,
        );

        expect(scanner.hasTorch).toBe(true);
        await scanner.setTorch(true);
        expect(withTorch.track.applyConstraints).toHaveBeenCalledWith({
            advanced: [{ torch: true }],
        });

        const without = harness(['A'], false);
        expect(
            (
                await startScanner(
                    without.video as never,
                    vi.fn(),
                    without.deps as never,
                )
            ).hasTorch,
        ).toBe(false);
    });

    it('stop() releases the camera and ends the loop', async () => {
        const h = harness([null]);
        const scanner = await startScanner(
            h.video as never,
            vi.fn(),
            h.deps as never,
        );

        await tick(2);
        const calls = h.detector.detect.mock.calls.length;
        scanner.stop();
        await tick(5);

        expect(h.track.stop).toHaveBeenCalled();
        expect(h.video.srcObject).toBeNull();
        expect(h.detector.detect.mock.calls.length).toBe(calls);
    });

    it('does not open the camera when the detector cannot be created', async () => {
        const h = harness([null]);
        const createDetector = vi.fn(async () => {
            throw new Error('wasm failed');
        });

        await expect(
            startScanner(h.video as never, vi.fn(), {
                mediaDevices: h.mediaDevices,
                createDetector,
            } as never),
        ).rejects.toThrow('wasm failed');
        expect(h.mediaDevices.getUserMedia).not.toHaveBeenCalled();
    });

    it('releases the camera when play() rejects', async () => {
        const h = harness([null]);
        h.video.play.mockRejectedValueOnce(new Error('autoplay'));

        await expect(
            startScanner(h.video as never, vi.fn(), h.deps as never),
        ).rejects.toThrow('autoplay');
        expect(h.track.stop).toHaveBeenCalled();
        expect(h.video.srcObject).toBeNull();
    });

    it('rejects clearly when there is no mediaDevices', async () => {
        const h = harness([null]);

        await expect(
            startScanner(h.video as never, vi.fn(), {
                detector: h.detector,
                mediaDevices: undefined,
            } as never),
        ).rejects.toThrow(/not available/);
    });

    it('does not touch the track for a torch it does not have', async () => {
        const h = harness(['A'], false);
        const scanner = await startScanner(
            h.video as never,
            vi.fn(),
            h.deps as never,
        );

        await scanner.setTorch(true);

        expect(h.track.applyConstraints).not.toHaveBeenCalled();
    });

    it('runs one detect at a time, and ignores a result that lands after stop()', async () => {
        const h = harness([null]);
        let resolve!: (v: Array<{ rawValue: string }>) => void;
        h.detector.detect.mockImplementation(
            () => new Promise((r) => (resolve = r)),
        );
        const onCode = vi.fn();
        const scanner = await startScanner(
            h.video as never,
            onCode,
            h.deps as never,
        );

        await tick(4);
        expect(h.detector.detect).toHaveBeenCalledTimes(1);

        scanner.stop();
        resolve([{ rawValue: 'A' }]);
        await tick(2);

        expect(onCode).not.toHaveBeenCalled();
    });
});
