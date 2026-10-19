import { config } from '@vue/test-utils';

/**
 * `NativeSelect` reads Vue's SSR context (`useSSRContext()`), which a jsdom
 * mount does not provide, so Vue warns once per select. Those two warnings
 * are the only ones dropped here — every other warning is forwarded to the
 * console as Vue would print it. No real `v-scx` object is ever provided:
 * the select must keep behaving as it does in the browser.
 */
const SILENCED = [
    'Server rendering context not provided.',
    'injection "Symbol(v-scx)" not found.',
];

export function silenceNativeSelectSsrWarning(): void {
    config.global.config.warnHandler = (message, _instance, trace) => {
        if (SILENCED.some((text) => message.startsWith(text))) {
            return;
        }

        console.warn(`[Vue warn]: ${message}${trace ? `\n${trace}` : ''}`);
    };
}
