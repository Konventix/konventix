import type { Ref } from 'vue';
import { onMounted, ref } from 'vue';
import { choices as sponsorChoices } from '@/routes/admin/sponsors';

type Choice = Konventix.Sponsoring.Data.SponsorOptionData;

/**
 * The page brand's sponsors for a block editor: the composer's context
 * carries media and events only — Platform knows no sponsors — so the editor
 * asks Sponsoring's console endpoint once when it mounts. No brand (the
 * composer could not name one) means nothing to pick.
 */
export function useSponsorChoices(brandId: () => string | null): {
    choices: Ref<Choice[]>;
    loading: Ref<boolean>;
    failed: Ref<boolean>;
} {
    const choices = ref<Choice[]>([]);
    const loading = ref(true);
    const failed = ref(false);

    onMounted(async () => {
        const brand = brandId();

        if (brand === null) {
            loading.value = false;

            return;
        }

        try {
            const response = await fetch(
                sponsorChoices({ query: { brand } }).url,
                { headers: { Accept: 'application/json' } },
            );

            if (response.ok) {
                choices.value = (await response.json()) as Choice[];
            } else {
                failed.value = true;
            }
        } catch {
            failed.value = true;
        } finally {
            loading.value = false;
        }
    });

    return { choices, loading, failed };
}
