import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { useConsoleSelection } from '@/composables/useConsoleSelection';
import type { SearchScope } from '@/lib/consoleSearch';

export type ScopeOption = { value: SearchScope; label: string };

/**
 * The scope choices of the console search (D-SRC-08): the picked event, the picked
 * brand, and everything the person may see. The server only ever narrows from the
 * person's reach, so a choice here is a request, not a grant. A brand-level
 * person's reach is their one brand, so "everything" is theirs under the brand's
 * name; the control hides itself when there is only one choice.
 */
export function useSearchScopes() {
    const selection = useConsoleSelection();

    const options = computed<ScopeOption[]>(() => {
        const current = selection.value;

        if (current === null) {
            return [];
        }

        const brand = current.brands.find(
            (item) => item.id === current.brandId,
        );
        const event = current.events.find(
            (item) => item.id === current.eventId,
        );
        const result: ScopeOption[] = [];

        if (brand !== undefined && event !== undefined) {
            result.push({ value: 'event', label: event.name });
        }

        if (current.kind === 'operator') {
            if (brand !== undefined) {
                result.push({
                    value: 'brand',
                    label: trans('All of :brand', { brand: brand.name }),
                });
            }

            result.push({ value: 'all', label: trans('All brands') });
        } else if (brand !== undefined) {
            result.push({
                value: 'brand',
                label: trans('All of :brand', { brand: brand.name }),
            });
        }

        return result;
    });

    /** Everything the person may see, unless they are only ever in one brand. */
    const defaultScope = computed<SearchScope>(() =>
        selection.value?.kind === 'brand' ? 'brand' : 'all',
    );

    return { options, defaultScope };
}
