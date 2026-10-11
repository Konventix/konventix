import type { Ref } from 'vue';
import { onMounted, ref } from 'vue';
import { choices as competitionChoices } from '@/routes/admin/competitions';

type Choice = Konventix.Competition.Data.CompetitionChoiceData;

/**
 * The page brand's competitions for the "Competition prizes" block editor:
 * the composer's context carries media and events only — Platform knows no
 * competitions — so the editor asks Competition's console endpoint once
 * when it mounts. No brand means nothing to pick.
 */
export function useCompetitionChoices(brandId: () => string | null): {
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
                competitionChoices({ query: { brand } }).url,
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
