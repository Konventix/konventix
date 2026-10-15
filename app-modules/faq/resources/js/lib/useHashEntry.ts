import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import type { Ref } from 'vue';
import { slugFromHash } from './accordion';

/**
 * The entry slug named by the URL hash, kept current on `hashchange`, and
 * scrolled into view once its `<details>` has opened. Nothing touches
 * `window` before mount, so the server render stays safe.
 */
export function useHashEntry(): Ref<string | null> {
    const slug = ref<string | null>(null);

    const read = (): void => {
        slug.value = slugFromHash(window.location.hash);

        if (slug.value !== null) {
            const target = slug.value;

            void nextTick(() =>
                document
                    .getElementById(target)
                    ?.scrollIntoView({ block: 'start' }),
            );
        }
    };

    onMounted(() => {
        read();
        window.addEventListener('hashchange', read);
    });

    onBeforeUnmount(() => window.removeEventListener('hashchange', read));

    return slug;
}
