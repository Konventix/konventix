<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { trans, transChoice } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index as helpIndex } from '@/routes/faq';
import FaqCategorySection from '../../components/FaqCategorySection.vue';
import { countEntries, filterCategories } from '../../lib/accordion';
import { useHashEntry } from '../../lib/useHashEntry';

/**
 * The brand's help page. The search box is a real GET form (the same search
 * the server answers without JavaScript) that also filters the loaded
 * questions as you type.
 */
type Category = Konventix.Faq.Data.FaqCategoryPublicData;

const props = defineProps<{
    categories: Category[];
    query: string;
}>();

const term = ref(props.query);
const openSlug = useHashEntry();

const shown = computed(() => filterCategories(props.categories, term.value));
const total = computed(() => countEntries(shown.value));
const hasAny = computed(() => countEntries(props.categories) > 0);
const searched = computed(() => props.query !== '');

async function copyLink(slug: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(
            `${window.location.origin}${helpIndex().url}#${slug}`,
        );
        toast.success(trans('Link copied.'));
    } catch {
        toast.error(trans('The link could not be copied.'));
    }
}
</script>

<template>
    <Head :title="trans('Help')" />

    <div
        class="mx-auto flex w-full max-w-3xl flex-col gap-6 p-6 text-text lg:p-8"
    >
        <h1 class="text-2xl font-semibold text-text">{{ trans('Help') }}</h1>

        <form
            method="get"
            :action="helpIndex().url"
            role="search"
            class="flex flex-wrap items-end gap-2"
        >
            <div class="flex min-w-0 flex-1 flex-col gap-1.5">
                <Label for="faq-search">{{ trans('Search the help') }}</Label>
                <Input
                    id="faq-search"
                    v-model="term"
                    name="q"
                    type="search"
                    maxlength="100"
                    autocomplete="off"
                    aria-describedby="faq-results"
                />
            </div>
            <Button type="submit" variant="secondary">
                {{ trans('Search') }}
            </Button>
        </form>

        <p id="faq-results" role="status" class="text-sm text-text-muted">
            {{
                hasAny || searched
                    ? transChoice(
                          '{1} :count question|[0,*] :count questions',
                          total,
                      )
                    : ''
            }}
        </p>

        <p v-if="!hasAny && !searched" class="text-text-muted">
            {{ trans('No questions here yet.') }}
        </p>
        <p v-else-if="total === 0" class="text-text-muted">
            {{ trans('Nothing found for this search.') }}
            <a v-if="searched" :href="helpIndex().url" class="underline">
                {{ trans('Show all questions') }}
            </a>
        </p>

        <FaqCategorySection
            v-for="category in shown"
            :key="category.id"
            :category="category"
            :open-slug="openSlug"
            @copy="copyLink"
        />
    </div>
</template>
