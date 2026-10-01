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
    /** The camera actually in use (the track's own id), when the browser says. */
    deviceId: string | null;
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

    if (
        native === undefined ||
        typeof native.getSupportedFormats !== 'function'
    ) {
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

/**
 * The chosen camera is a hardware preference of this tablet, not pairing data,
 * so it lives in localStorage and deliberately NOT in IndexedDB: lib/store.ts
 * `wipeAll()` (Reset device) leaves it alone, and the next pairing on the same
 * tablet keeps its camera.
 */
export const CAMERA_STORAGE_KEY = 'konventix-entrance-camera';

export type CameraStorage = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>;

export type CameraOption = { deviceId: string; label: string };

const defaultStorage = (): CameraStorage | undefined => {
    try {
        return globalThis.localStorage;
    } catch {
        // Access itself can throw (blocked site data).
        return undefined;
    }
};

export function rememberedCamera(
    storage: CameraStorage | undefined = defaultStorage(),
): string | null {
    try {
        const id = storage?.getItem(CAMERA_STORAGE_KEY);

        return id === null || id === undefined || id === '' ? null : id;
    } catch {
        return null;
    }
}

export function rememberCamera(
    deviceId: string,
    storage: CameraStorage | undefined = defaultStorage(),
): void {
    try {
        storage?.setItem(CAMERA_STORAGE_KEY, deviceId);
    } catch {
        // Private mode: the choice just does not outlive this session.
    }
}

export function forgetCamera(
    storage: CameraStorage | undefined = defaultStorage(),
): void {
    try {
        storage?.removeItem(CAMERA_STORAGE_KEY);
    } catch {
        // Nothing to forget where nothing can be stored.
    }
}

/** The video inputs, labelled "Camera 1/2/…" where the browser gives no label. */
export async function listCameras(
    mediaDevices:
        Pick<MediaDevices, 'enumerateDevices'> | undefined = globalThis
        .navigator?.mediaDevices,
    fallbackLabel: (position: number) => string = (position) =>
        `Camera ${position}`,
): Promise<CameraOption[]> {
    try {
        const devices = (await mediaDevices?.enumerateDevices()) ?? [];

        return (
            devices
                // Before permission the ids are empty: nothing to key or pick yet.
                .filter(
                    (each) =>
                        each.kind === 'videoinput' && each.deviceId !== '',
                )
                .map((each, index) => ({
                    deviceId: each.deviceId,
                    label:
                        each.label !== ''
                            ? each.label
                            : fallbackLabel(index + 1),
                }))
        );
    } catch {
        return [];
    }
}

type ScannerDeps = {
    detector: Detector;
    createDetector: () => Promise<Detector>;
    mediaDevices: Pick<MediaDevices, 'getUserMedia'> | undefined;
    now: () => number;
    storage: CameraStorage | undefined;
    /** Start on this camera instead of the remembered one. */
    deviceId: string | null;
};

const REAR_CAMERA: MediaStreamConstraints = {
    video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 } },
    audio: false,
};

/**
 * Why a chosen camera cannot be used: unplugged or ids rotated, or busy
 * (a USB camera another app holds). Permission errors are not in the list:
 * those keep the 'denied' flow.
 */
export function isStalePreference(error: unknown): boolean {
    const name = error instanceof Error ? error.name : '';

    return [
        'OverconstrainedError',
        'NotFoundError',
        'NotReadableError',
        'AbortError',
        'TrackStartError',
    ].includes(name);
}

async function openStream(
    mediaDevices: Pick<MediaDevices, 'getUserMedia'>,
    deps: Partial<ScannerDeps>,
): Promise<MediaStream> {
    const storage = 'storage' in deps ? deps.storage : defaultStorage();
    const wanted = deps.deviceId ?? rememberedCamera(storage);

    if (wanted === null) {
        return mediaDevices.getUserMedia(REAR_CAMERA);
    }

    try {
        return await mediaDevices.getUserMedia({
            video: { deviceId: { exact: wanted }, width: { ideal: 1280 } },
            audio: false,
        });
    } catch (error) {
        if (!isStalePreference(error)) {
            throw error;
        }

        // Never leave the door without a camera because of a stale preference.
        forgetCamera(storage);

        return mediaDevices.getUserMedia(REAR_CAMERA);
    }
}

/** Why the camera did not start: the guest said no, or there is nothing to use. */
export function cameraFailure(error: unknown): 'denied' | 'unavailable' {
    const name = error instanceof Error ? error.name : '';

    return name === 'NotAllowedError' || name === 'SecurityError'
        ? 'denied'
        : 'unavailable';
}

export async function startScanner(
    video: HTMLVideoElement,
    onCode: (code: string) => void,
    deps: Partial<ScannerDeps> = {},
): Promise<Scanner> {
    const mediaDevices =
        'mediaDevices' in deps
            ? deps.mediaDevices
            : (globalThis.navigator?.mediaDevices as MediaDevices | undefined);

    if (mediaDevices === undefined) {
        throw new Error('Camera access is not available in this browser.');
    }

    // The slow part (the lazy fallback and its wasm) happens with the camera off.
    const detector =
        deps.detector ?? (await (deps.createDetector ?? createDetector)());

    const stream = await openStream(mediaDevices, deps);

    const release = () => {
        stream.getTracks().forEach((each) => each.stop());
        video.srcObject = null;
    };

    try {
        video.srcObject = stream;
        await video.play();
    } catch (error) {
        release();

        throw error;
    }

    const deduper = createDeduper(DEDUPE_MS, deps.now ?? Date.now);
    const track = stream.getVideoTracks()[0];
    const capabilities = (track?.getCapabilities?.() ?? {}) as {
        torch?: boolean;
    };
    const hasTorch = capabilities.torch === true;
    const deviceId = track?.getSettings?.().deviceId ?? null;

    let paused = false;
    let busy = false;
    let stopped = false;

    const timer = setInterval(async () => {
        if (busy || stopped || video.readyState < 2) {
            return;
        }

        busy = true;

        try {
            let found: Detected[];

            try {
                found = await detector.detect(video);
            } catch {
                // A frame that cannot be decoded is not an error; try the next.
                return;
            }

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
        } finally {
            busy = false;
        }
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
            release();
        },
        hasTorch,
        deviceId,
        setTorch: async (on: boolean) => {
            if (!hasTorch || stopped) {
                return;
            }

            await track?.applyConstraints({
                advanced: [{ torch: on } as MediaTrackConstraintSet],
            });
        },
    };
}
