import type { DOMWrapper, VueWrapper } from '@vue/test-utils';

/**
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
