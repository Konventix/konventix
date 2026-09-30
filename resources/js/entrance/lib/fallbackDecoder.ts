import {
    BarcodeDetector,
    setZXingModuleOverrides,
} from 'barcode-detector/ponyfill';
import wasmUrl from 'zxing-wasm/reader/zxing_reader.wasm?url';

/**
 * The QR decoder for browsers without a native `BarcodeDetector` (iOS Safari,
 * D-ENT-09). Loaded lazily by `camera.ts`; nothing else imports it.
 *
 * zxing-wasm fetches its `.wasm` from a CDN unless told otherwise. A door
 * tablet must decode with no uplink, so the binary is a Vite asset served
 * from our own origin and precached by the service worker (vite.config.ts,
 * `build/assets/*.wasm`).
 *
 * The overrides come from `barcode-detector/ponyfill`, not from
 * `zxing-wasm/reader`: the ponyfill bundles its own copy of the reader, so
 * overrides set on the standalone package would never reach it. The
 * `zxing-wasm` dependency is pinned to the exact version that copy was built
 * from, so the wasm binary matches its glue code.
 */
setZXingModuleOverrides({
    locateFile: (path: string, prefix: string) =>
        path.endsWith('.wasm') ? wasmUrl : prefix + path,
});

export { BarcodeDetector };
