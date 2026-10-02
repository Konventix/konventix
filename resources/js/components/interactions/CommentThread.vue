<script setup lang="ts">
import { computed, ref } from 'vue';
import CommentController from '@/actions/Konventix/Platform/Http/Controllers/Interactions/CommentController';
import ReportController from '@/actions/Konventix/Platform/Http/Controllers/Interactions/ReportController';
import SubjectCommentController from '@/actions/Konventix/Platform/Http/Controllers/Interactions/SubjectCommentController';
import { Button } from '@/components/ui/button';
import { sendJson } from '@/lib/interactions/request';
import {
    assembleThreads,
    mergeThreads,
    withComment,
    withoutComment,
} from '@/lib/interactions/threads';
import CommentComposer from './CommentComposer.vue';
import CommentItem from './CommentItem.vue';
import ReportDialog from './ReportDialog.vue';

/**
 * A subject's comments (ADR-0076): thread roots oldest first with one reply
 * level, "Load more" through the cursor, the composer, and the notice that
 * a premoderated subject shows comments after approval. The first page
 * comes from the page's props (server-rendered); later pages from JSON.
 */
type Page = Konventix.Platform.Data.Interactions.CommentPageData;
type Comment = Konventix.Platform.Data.Interactions.CommentData;

const props = defineProps<{
    subject: { module: string; type: string; id: string };
    initial: Page;
}>();

const threads = ref(assembleThreads(props.initial.comments));
const nextCursor = ref(props.initial.nextCursor);
const total = ref(props.initial.total);
const loading = ref(false);
const loadError = ref<string | null>(null);
const replyingTo = ref<string | null>(null);
const reporting = ref<Comment | null>(null);

const params = computed(() => ({
    module: props.subject.module,
    type: props.subject.type,
    id: props.subject.id,
}));

async function loadMore(): Promise<void> {
    if (nextCursor.value === null || loading.value) {
        return;
    }

    loading.value = true;
    const answer = await sendJson<Page>(
        SubjectCommentController.index(params.value, {
            query: { cursor: nextCursor.value },
        }).url,
        'get',
    );
    loading.value = false;

    if (answer.ok) {
        threads.value = mergeThreads(threads.value, answer.data.comments);
        nextCursor.value = answer.data.nextCursor;
    } else {
        loadError.value = answer.message;
    }
}

function posted(comment: Comment): void {
    threads.value = withComment(threads.value, comment);
    replyingTo.value = null;

    if (comment.state === 'visible') {
        total.value++;
    }
}

function removed(id: string): void {
    threads.value = withoutComment(threads.value, id);
    total.value = Math.max(0, total.value - 1);
}
</script>

<template>
    <section class="flex flex-col gap-4" :aria-label="$t('Comments')">
        <h2 class="text-lg font-semibold text-text">
            {{
                $tChoice(
                    '{0} No comments yet|{1} :count comment|[2,*] :count comments',
                    total,
                )
            }}
        </h2>

        <p
            v-if="initial.mode === 'premoderated'"
            class="text-sm text-text-muted"
        >
            {{ $t('Comments appear after a moderator approved them.') }}
        </p>

        <CommentComposer
            v-if="initial.canComment"
            :submit-url="SubjectCommentController.store(params).url"
            :placeholder="$t('Write a comment')"
            @posted="posted"
        />
        <p
            v-else-if="initial.mode !== 'off' && !initial.signedIn"
            class="text-sm text-text-muted"
        >
            {{ $t('Sign in to comment.') }}
        </p>

        <ol class="flex flex-col gap-4">
            <li
                v-for="thread in threads"
                :key="thread.root.id"
                class="flex flex-col gap-3"
            >
                <CommentItem
                    :comment="thread.root"
                    :can-reply="
                        initial.canComment && thread.root.state === 'visible'
                    "
                    :can-react="initial.canComment"
                    @reply="replyingTo = thread.root.id"
                    @report="reporting = thread.root"
                    @deleted="removed(thread.root.id)"
                />
                <ol
                    v-if="
                        thread.replies.length > 0 ||
                        replyingTo === thread.root.id
                    "
                    class="ml-6 flex flex-col gap-3 border-l border-border pl-4"
                >
                    <li v-for="reply in thread.replies" :key="reply.id">
                        <CommentItem
                            :comment="reply"
                            :can-reply="initial.canComment"
                            :can-react="initial.canComment"
                            @reply="replyingTo = thread.root.id"
                            @report="reporting = reply"
                            @deleted="removed(reply.id)"
                        />
                    </li>
                    <li v-if="replyingTo === thread.root.id">
                        <CommentComposer
                            :submit-url="
                                CommentController.reply(thread.root.id).url
                            "
                            :placeholder="$t('Write a reply')"
                            autofocus
                            @posted="posted"
                            @cancel="replyingTo = null"
                        />
                    </li>
                </ol>
            </li>
        </ol>

        <Button
            v-if="nextCursor !== null"
            variant="outline"
            :disabled="loading"
            @click="loadMore"
        >
            {{ $t('Load more comments') }}
        </Button>
        <p v-if="loadError" class="text-sm text-danger" role="status">
            {{ loadError }}
        </p>

        <ReportDialog
            :open="reporting !== null"
            :url="reporting ? ReportController.comment(reporting.id).url : null"
            :excerpt="reporting?.body ?? null"
            @close="reporting = null"
        />
    </section>
</template>
