<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { toast } from 'vue-sonner';
import CommentController from '@/actions/Konventix/Platform/Http/Controllers/Interactions/CommentController';
import ReactionController from '@/actions/Konventix/Platform/Http/Controllers/Interactions/ReactionController';
import { Button } from '@/components/ui/button';
import { useConfirm } from '@/composables/useConfirm';
import { formatDateTime } from '@/lib/datetime';
import { sendJson } from '@/lib/interactions/request';
import CommentBody from './CommentBody.vue';
import LikeButton from './LikeButton.vue';

/** One comment with its actions (D-INT-03, D-INT-04). */
type Comment = Konventix.Platform.Data.Interactions.CommentData;

const props = defineProps<{
    comment: Comment;
    canReply: boolean;
    canReact: boolean;
}>();

const emit = defineEmits<{ reply: []; report: []; deleted: [] }>();

const ask = useConfirm();

async function remove(event: Event): Promise<void> {
    const trigger = event.currentTarget as HTMLElement | null;
    const confirmed = await ask(
        {
            title: trans('Delete comment'),
            body: trans('The comment disappears for everyone.'),
            confirmLabel: trans('Delete'),
            destructive: true,
        },
        trigger,
    );

    if (!confirmed) {
        return;
    }

    const answer = await sendJson<null>(
        CommentController.destroy(props.comment.id).url,
        'delete',
    );

    if (answer.ok) {
        emit('deleted');
    } else {
        toast.error(answer.message);
    }
}
</script>

<template>
    <article :id="`comment-${comment.id}`" class="flex flex-col gap-1">
        <header class="flex flex-wrap items-baseline gap-2 text-sm">
            <template v-if="comment.body !== null">
                <span v-if="comment.authorDeleted" class="text-text-muted">{{
                    $t('Deleted account')
                }}</span>
                <a
                    v-else-if="comment.authorHandle && comment.authorProfileUrl"
                    :href="comment.authorProfileUrl"
                    class="font-medium text-text underline"
                    >@{{ comment.authorHandle }}</a
                >
                <span
                    v-else-if="comment.authorHandle"
                    class="font-medium text-text"
                    >@{{ comment.authorHandle }}</span
                >
                <span v-else class="text-text-muted">{{ $t('Member') }}</span>
                <time
                    class="text-xs text-text-muted"
                    :datetime="comment.postedAt"
                    >{{ formatDateTime(comment.postedAt) }}</time
                >
            </template>
        </header>

        <p v-if="comment.body === null" class="text-sm text-text-muted italic">
            {{ $t('This comment is no longer available.') }}
        </p>
        <template v-else>
            <p
                v-if="comment.state === 'pending'"
                class="w-fit rounded-controls bg-surface-muted px-2 py-1 text-xs text-text-muted"
            >
                {{ $t('Waiting for approval — only you can see this.') }}
            </p>
            <CommentBody :body="comment.body" />

            <div class="flex flex-wrap items-center gap-1">
                <LikeButton
                    v-if="comment.state === 'visible'"
                    :url="{
                        store: ReactionController.storeComment(comment.id).url,
                        destroy: ReactionController.destroyComment(comment.id)
                            .url,
                    }"
                    :count="comment.reactionCount"
                    :reacted="comment.hasReacted"
                    :can-react="canReact && !comment.isMine"
                    :label="$t('comment')"
                />
                <Button
                    v-if="canReply"
                    type="button"
                    variant="ghost"
                    size="sm"
                    @click="emit('reply')"
                    >{{ $t('Reply') }}</Button
                >
                <Button
                    v-if="!comment.isMine && comment.state === 'visible'"
                    type="button"
                    variant="ghost"
                    size="sm"
                    @click="emit('report')"
                    >{{ $t('Report') }}</Button
                >
                <Button
                    v-if="comment.canDelete"
                    type="button"
                    variant="ghost"
                    size="sm"
                    @click="remove"
                    >{{ $t('Delete') }}</Button
                >
            </div>
        </template>
    </article>
</template>
