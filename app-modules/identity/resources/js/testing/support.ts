import { config } from '@vue/test-utils';
import type { DOMWrapper, VueWrapper } from '@vue/test-utils';

/**
 * Test support for the identity console components. brandShapeScope.test.ts
 * globs app-modules too, so this file is safe only because no brand page
 * imports it; keep it that way.
 *
 * Test helper: choose the `index`-th option of a native select the way a
 * person does. `DOMWrapper#setSelected` is typed private in the installed
 * @vue/test-utils, so this sets the option and fires `change` itself.
 */
export async function selectOption(
    select: DOMWrapper<Element> | VueWrapper,
    index: number,
): Promise<void> {
    const option = select.findAll('option')[index].element as HTMLOptionElement;

    option.selected = true;
    await select.trigger('change');
}

/**
 * NativeSelect calls `useSSRContext()`, which warns in jsdom where no server
 * render exists. Swallows exactly that warning (and the `v-scx` injection
 * warning that comes with it) for the calling spec file; every other Vue
 * warning is printed as before. Never provide a `v-scx`
 * object instead: that flips NativeSelect into its server-rendering branch.
 */
export function silenceSsrContextWarning(): void {
    config.global.config.warnHandler = (message, _instance, trace) => {
        if (
            message.startsWith('Server rendering context not provided') ||
            message === 'injection "Symbol(v-scx)" not found.'
        ) {
            return;
        }

        console.warn(`[Vue warn]: ${message}${trace ? `\n${trace}` : ''}`);
    };
}
