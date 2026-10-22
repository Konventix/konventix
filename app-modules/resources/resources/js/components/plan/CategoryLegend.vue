<script setup lang="ts">
/**
 * The category legend above the plan (design §7.4): every category of the
 * event, dimmed when it is not one of the claim's own — the name carries
 * the distinction, colour is never the only cue (ADR-0055). Split out of
 * `Pick.vue` purely to keep the page near the project's size guideline. The
 * organiser's plan view (F3b) reuses it with every category "yours" and,
 * for the projector, `large`.
 */
type Category = Konventix.Resources.Data.CategoryData;

defineProps<{
    categories: Category[];
    claimResourceTypeIds: string[];
    large?: boolean;
}>();
</script>

<template>
    <ul
        class="flex flex-wrap text-text-muted"
        :class="large ? 'gap-5 text-lg' : 'gap-3 text-xs'"
        :aria-label="$t('Categories')"
    >
        <li
            v-for="category in categories"
            :key="category.id"
            class="inline-flex items-center gap-1"
        >
            <span
                class="inline-block rounded-controls-sm"
                :class="[
                    large ? 'size-5' : 'size-3',
                    claimResourceTypeIds.includes(category.id)
                        ? ''
                        : 'opacity-40',
                ]"
                :style="{ background: `var(--${category.token})` }"
                aria-hidden="true"
            />
            {{ category.name
            }}<template v-if="!claimResourceTypeIds.includes(category.id)">
                {{ $t('(not yours)') }}</template
            >
        </li>
    </ul>
</template>
