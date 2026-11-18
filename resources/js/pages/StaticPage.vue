<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Flag } from '@lucide/vue';
import { ref } from 'vue';
import ReactionController from '@/actions/Konventix/Platform/Http/Controllers/Interactions/ReactionController';
import ReportController from '@/actions/Konventix/Platform/Http/Controllers/Interactions/ReportController';
import CommentThread from '@/components/interactions/CommentThread.vue';
import LikeButton from '@/components/interactions/LikeButton.vue';
import ReportDialog from '@/components/interactions/ReportDialog.vue';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';

/**
 * Renders a brand static page from its resolved block list. The component map
 * resolves through the registered-component convention
 * (`<module>/<path>` — see lib/moduleComponents.ts), so a module
 * contributing a block type ships its own Vue component and no host-side
 * map exists to edit (ADR-0003).
 *
 * A page whose editors switched the discussion on (#802) also gets the
 * gallery's section under its blocks: like, report and the comment thread,
 * the shared interactions components fed by `interactions` (ADR-0076).
 */
const props = defineProps<{
    title: string;
    blocks: Konventix.Platform.Data.RenderedBlockData[];
    interactions?: Konventix.Platform.Data.Interactions.SubjectInteractionsData | null;
}>();

const reporting = ref(false);
</script>

<template>
    <Head :title="title" />

    <div
        class="mx-auto flex w-full max-w-5xl flex-col gap-10 p-6 text-text lg:p-8"
    >
        <!--
                A hero block already carries a prominent heading, so the page
                title is not repeated above it — plain pages (imprint, about)
                have no hero and keep the title as their only heading.
            -->
        <h1
            v-if="props.blocks[0]?.key !== 'hero'"
            class="text-3xl font-semibold text-text"
        >
            {{ title }}
        </h1>

        <template
            v-for="(block, index) in props.blocks"
            :key="`${block.key}-${index}`"
        >
            <component
                :is="resolveRegisteredComponent(block.component)"
                v-if="resolveRegisteredComponent(block.component)"
                v-bind="block.props"
            />
        </template>

        <section
            v-if="props.interactions"
            :aria-label="$t('Discussion')"
            class="flex flex-col gap-4"
        >
            <div class="flex items-center gap-2">
                <LikeButton
                    :url="{
                        store: ReactionController.storeSubject(
                            props.interactions,
                        ).url,
                        destroy: ReactionController.destroySubject(
                            props.interactions,
                        ).url,
                    }"
                    :count="props.interactions.reactionCount"
                    :reacted="props.interactions.hasReacted"
                    :can-react="props.interactions.canReact"
                    :label="title"
                />
                <button
                    v-if="props.interactions.canReport"
                    type="button"
                    class="inline-flex items-center gap-1 rounded-controls px-2 py-1 text-sm text-text-muted hover:bg-surface-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    @click="reporting = true"
                >
                    <Flag class="size-4" aria-hidden="true" />
                    {{ $t('Report') }}
                </button>
            </div>

            <CommentThread
                v-if="props.interactions.comments !== null"
                :subject="{
                    module: props.interactions.module,
                    type: props.interactions.type,
                    id: props.interactions.id,
                }"
                :initial="props.interactions.comments"
            />
        </section>

        <ReportDialog
            v-if="props.interactions"
            :open="reporting"
            :url="ReportController.subject(props.interactions).url"
            :excerpt="title"
            @close="reporting = false"
        />
    </div>
</template>
