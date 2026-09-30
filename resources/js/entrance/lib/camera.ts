/**
 * QR scanning for the door (D-ENT-09): the native `BarcodeDetector` where the
 * browser has it and detects `qr_code`, otherwise the ZXing-WASM ponyfill,
 * loaded lazily so Android/Chrome never downloads it. The console's Check-in
 * tab (slice 3) imports this file too, so both surfaces decode the same way.
 */

export const DEDUPE_MS = 3000;
export const POLL_MS = 120;

export type Scanner = {
    pause(): void;
    resume(): void;
    stop(): void;
    hasTorch: boolean;
    setTorch(on: boolean): Promise<void>;
};

type Detected = { rawValue: string };

export type Detector = { detect(source: unknown): Promise<Detected[]> };

type DetectorConstructor = {
    new (options?: { formats?: string[] }): Detector;
    getSupportedFormats?: () => Promise<string[]>;
};

type DetectorScope = { BarcodeDetector?: DetectorConstructor };

const globalScope = (): DetectorScope => globalThis as unknown as DetectorScope;

export async function decoderKind(
    scope: DetectorScope = globalScope(),
): Promise<'native' | 'fallback'> {
    const native = scope.BarcodeDetector;

    if (native === undefined || typeof native.getSupportedFormats !== 'function') {
        return 'fallback';
    }

    try {
        return (await native.getSupportedFormats()).includes('qr_code')
            ? 'native'
            : 'fallback';
    } catch {
        return 'fallback';
    }
}

function loadFallback(): Promise<DetectorConstructor> {
    return import('./fallbackDecoder').then(
        (module) => module.BarcodeDetector as unknown as DetectorConstructor,
    );
}

export async function createDetector(
    scope: DetectorScope = globalScope(),
    load: () => Promise<DetectorConstructor> = loadFallback,
): Promise<Detector> {
    const Ctor =
        (await decoderKind(scope)) === 'native'
            ? (scope.BarcodeDetector as DetectorConstructor)
            : await load();

    return new Ctor({ formats: ['qr_code'] });
}

/**
 * The same code inside the window is ignored, where the window runs from the
 * last time the code was *seen*: a guest who keeps the ticket in front of the
 * lens after a green verdict must not be scanned a second time (and turned
 * away as a re-entry). The code has to leave the frame for the whole window.
 */
export function createDeduper(
    windowMs: number = DEDUPE_MS,
    now: () => number = Date.now,
) {
    let lastCode: string | null = null;
    let lastSeenAt = 0;

    return {
        accept(code: string): boolean {
            const at = now();
            const repeat = code === lastCode && at - lastSeenAt < windowMs;

            lastCode = code;
            lastSeenAt = at;

            return !repeat;
        },
        /** A sighting while paused: refreshes the same code, admits nothing new. */
        touch(code: string): void {
            if (code === lastCode) {
                lastSeenAt = now();
            }
        },
    };
}

type ScannerDeps = {
    detector: Detector;
    mediaDevices: Pick<MediaDevices, 'getUserMedia'>;
    now: () => number;
};

export async function startScanner(
    video: HTMLVideoElement,
    onCode: (code: string) => void,
    deps: Partial<ScannerDeps> = {},
): Promise<Scanner> {
    const mediaDevices = deps.mediaDevices ?? navigator.mediaDevices;

    const stream = await mediaDevices.getUserMedia({
        video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 } },
        audio: false,
    });

    video.srcObject = stream;
    await video.play();

    const detector = deps.detector ?? (await createDetector());
    const deduper = createDeduper(DEDUPE_MS, deps.now ?? Date.now);
    const track = stream.getVideoTracks()[0];
    const capabilities = (track?.getCapabilities?.() ?? {}) as { torch?: boolean };

    let paused = false;
    let busy = false;
    let stopped = false;

    const timer = setInterval(() => {
        if (busy || stopped || video.readyState < 2) {
            return;
        }

        busy = true;

        detector
            .detect(video)
            .then((found) => {
                const code = found[0]?.rawValue;

                if (code === undefined || code === '' || stopped) {
                    return;
                }

                if (paused) {
                    deduper.touch(code);
                } else if (deduper.accept(code)) {
                    paused = true;
                    onCode(code);
                }
            })
            .catch(() => {
                // A frame that cannot be decoded is not an error; try the next.
            })
            .finally(() => {
                busy = false;
            });
    }, POLL_MS);

    return {
        pause: () => {
            paused = true;
        },
        resume: () => {
            paused = false;
        },
        stop: () => {
            stopped = true;
            clearInterval(timer);
            stream.getTracks().forEach((each) => each.stop());
            video.srcObject = null;
        },
        hasTorch: capabilities.torch === true,
        setTorch: async (on: boolean) => {
            await track?.applyConstraints({
                advanced: [{ torch: on } as MediaTrackConstraintSet],
            });
        },
    };
}
