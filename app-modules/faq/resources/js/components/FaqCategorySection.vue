<script setup lang="ts">
import { Link2 } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { Button } from '@/components/ui/button';

/**
 * One category of the help page. The answers are in the server-rendered HTML
 * inside closed `<details>`, so the page reads and searches without JavaScript;
 * the hash opens the matching one.
 */
type Category = Konventix.Faq.Data.FaqCategoryPublicData;

defineProps<{ category: Category; openSlug: string | null }>();
const emit = defineEmits<{ copy: [slug: string] }>();
</script>

<template>
    <section
        :id="category.slug"
        class="flex scroll-mt-20 flex-col gap-3"
        :aria-labelledby="`${category.slug}-title`"
    >
        <h2
            :id="`${category.slug}-title`"
            class="text-xl font-semibold text-text"
        >
            {{ category.title }}
        </h2>
        <p v-if="category.description" class="text-text-muted">
            {{ category.description }}
        </p>

        <details
            v-for="entry in category.entries"
            :id="entry.slug"
            :key="entry.id"
            :open="entry.slug === openSlug"
            class="group scroll-mt-20 rounded-surfaces edge-surfaces border-border bg-surface"
        >
            <summary
                class="flex min-h-11 cursor-pointer items-center justify-between gap-3 px-4 py-3 font-medium text-text focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
            >
                <span>{{ entry.question }}</span>
                <span
                    v-if="entry.visibility === 'members'"
                    class="text-sm text-text-muted"
                    >{{ trans('Members only') }}</span
                >
            </summary>
            <div class="flex flex-col gap-3 border-t border-border px-4 py-3">
                <!-- Rendered server-side by FaqMarkdown, which strips raw HTML. -->
                <!-- eslint-disable-next-line vue/no-v-html -->
                <div class="faq-answer text-text" v-html="entry.answerHtml" />
                <Button
                    variant="ghost"
                    size="sm"
                    class="self-start"
                    @click="emit('copy', entry.slug)"
                >
                    <Link2 class="size-4" aria-hidden="true" />
                    {{ trans('Copy link') }}
                </Button>
            </div>
        </details>
    </section>
</template>

<style scoped>
/*
 * Rendered Markdown cannot carry utility classes — the few element rules an
 * answer uses, on semantic tokens only (ADR-0008). The HTML comes from
 * FaqMarkdown, which strips raw HTML and refuses unsafe links.
 */
.faq-answer {
    display: flex;
    flex-direction: column;
    gap: 0.75rem;
}

.faq-answer :deep(ul),
.faq-answer :deep(ol) {
    padding-left: 1.5rem;
    list-style: revert;
}

.faq-answer :deep(a) {
    color: var(--accent);
    text-decoration: underline;
}

.faq-answer :deep(img) {
    max-width: 100%;
    height: auto;
}

.faq-answer :deep(table) {
    border-collapse: collapse;
}

.faq-answer :deep(th),
.faq-answer :deep(td) {
    border: 1px solid var(--border);
    padding: 0.375rem 0.75rem;
    text-align: left;
}
</style>
