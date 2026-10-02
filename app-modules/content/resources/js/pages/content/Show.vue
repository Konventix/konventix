<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { computed } from 'vue';
import CommentThread from '@/components/interactions/CommentThread.vue';
import { formatDateTime } from '@/lib/datetime';
import { index as newsIndex } from '@/routes/content';

/**
 * One entry and its comment thread (the interactions service, ADR-0076).
 *
 * The body renders as plain text with preserved line breaks — deliberately
 * not `v-html`. Entries are written in the operator console by trusted
 * editors today, but an XSS sink on every brand's public pages is not the
 * place to rely on that; rich text arrives with a sanitizer, not before
 * (`TODO.md`).
 *
 * People are handles (ADR-0065): the byline prints `@username`, linked to
 * the profile only when the server sent a URL — Community is active for
 * this brand. The display name is never in the props.
 */
type Props = {
    entry: Konventix.Content.Data.PublicEntryData;
    comments: Konventix.Platform.Data.Interactions.CommentPageData | null;
};

const props = defineProps<Props>();

const page = usePage();

/** The brand's language on its own text, when the reader reads another. */
const contentLang = computed(() =>
    page.props.contentLocale !== page.props.locale
        ? page.props.contentLocale
        : undefined,
);

function formatDate(value: string | null): string {
    return formatDateTime(value, { dateStyle: 'long', timeStyle: 'short' });
}
</script>

<template>
    <Head :title="props.entry.title" />

    <div
        class="mx-auto flex w-full max-w-3xl flex-col gap-8 p-6 text-text lg:p-8"
    >
        <Link
            :href="newsIndex().url"
            class="inline-flex items-center gap-1 text-sm text-text-muted hover:text-text"
        >
            <ArrowLeft class="size-4" />
            {{ $t('All news') }}
        </Link>

        <article class="flex flex-col gap-4">
            <div
                class="flex items-center gap-2 text-xs tracking-wide text-text-muted uppercase"
            >
                <span
                    v-if="props.entry.urgency === 'urgent'"
                    class="rounded-controls-pill edge-controls-flat bg-danger/15 px-2 py-0.5 text-danger shadow-controls-flat"
                >
                    {{ $t('Urgent') }}
                </span>
                <time :datetime="props.entry.publishedAt ?? undefined">
                    {{ formatDate(props.entry.publishedAt) }}
                </time>
                <span v-if="props.entry.authorUsername">
                    ·
                    <Link
                        v-if="props.entry.authorProfileUrl"
                        :href="props.entry.authorProfileUrl"
                        class="hover:text-accent"
                    >
                        @{{ props.entry.authorUsername }}
                    </Link>
                    <template v-else
                        >@{{ props.entry.authorUsername }}</template
                    >
                </span>
            </div>

            <!--
                Title, teaser and body are the brand's text, written in the
                brand's language; the chrome around them speaks the reader's.
                Where the two differ the container says so (ADR-0068 §7,
                ADR-0055), so a screen reader switches voice.
            -->
            <h1 class="text-3xl font-semibold" :lang="contentLang">
                {{ props.entry.title }}
            </h1>

            <p
                v-if="props.entry.teaser"
                class="text-lg text-text-muted"
                :lang="contentLang"
            >
                {{ props.entry.teaser }}
            </p>

            <div
                v-if="props.entry.body"
                class="text-base leading-relaxed whitespace-pre-line"
                :lang="contentLang"
            >
                {{ props.entry.body }}
            </div>
        </article>

        <CommentThread
            v-if="props.comments !== null"
            :subject="{ module: 'content', type: 'entry', id: props.entry.id }"
            :initial="props.comments"
        />
    </div>
</template>
