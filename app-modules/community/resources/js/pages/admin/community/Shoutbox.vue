<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import ModerationController from '@/actions/Konventix/Community/Http/Controllers/ModerationController';
import AdminPageHeader from '@/components/admin/AdminPageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDateTime } from '@/lib/datetime';
import { show as showEvent } from '@/routes/admin/events';
import MuteForm from '../../../components/moderation/MuteForm.vue';

/**
 * One event's shoutbox desk (design §8): the people
 * currently muted, the lock switch and the latest lines. Console copy, so
 * English (ADR-0001); what participants read — the mute reason — is typed
 * here but shown to them in the room.
 *
 * Gated on `ModerateCommunity` alone (D-COM-04): whoever works this desk
 * needs no admission to the event.
 *
 * The three verbs of D-COM-08: remove a line (reason required, kept for the
 * desk), mute a person for a time with a reason they are shown, lock the
 * wall. A removal and a lock ask for their reason in a prompt, as the
 * programme editor's cancel does; the mute is a form, because its reason is
 * a sentence somebody will read and its duration is a choice.
 */
const props = defineProps<{
    desk: Konventix.Community.Data.ShoutboxModerationData;
}>();

const page = usePage();
const errors = computed(
    () => page.props.errors as Record<string, string | undefined>,
);

const room = computed(() => props.desk.room);
const eventId = computed(() => props.desk.eventId);

/** Whom the mute form is about; null while it is closed. */
const muteTarget = ref<{ userId: string; name: string } | null>(null);

/** A person's label: the display name, else `@username`, else a stand-in. */
function personLabel(
    displayName: string | null,
    username: string | null,
): string {
    if (displayName) {
        return displayName;
    }

    return username ? `@${username}` : trans('Unknown participant');
}

function openMute(
    userId: string,
    displayName: string | null,
    username: string | null,
): void {
    muteTarget.value = { userId, name: personLabel(displayName, username) };
}

function unmute(userId: string): void {
    router.delete(ModerationController.unmute([eventId.value, userId]).url, {
        preserveScroll: true,
    });
}

/** The tombstone keeps this reason for the desk; the room never sees it. */
function removeLine(messageId: string): void {
    const reason = window.prompt(
        trans('Why is this line removed? Only the desk sees this.'),
    );

    if (reason === null) {
        return;
    }

    router.delete(ModerationController.remove([eventId.value, messageId]).url, {
        data: { reason },
        preserveScroll: true,
    });
}

function lock(): void {
    const reason = window.prompt(
        trans(
            'Lock the wall? Everything stays readable; nobody can post. Optional note for the desk:',
        ),
        '',
    );

    if (reason === null) {
        return;
    }

    router.post(
        ModerationController.lock(eventId.value).url,
        { reason: reason === '' ? null : reason },
        { preserveScroll: true },
    );
}

function unlock(): void {
    router.delete(ModerationController.unlock(eventId.value).url, {
        preserveScroll: true,
    });
}
</script>

<template>
    <Head :title="$t('Shoutbox')" />

    <div class="flex max-w-4xl flex-col gap-6">
        <AdminPageHeader
            :title="$t('Shoutbox')"
            :description="
                $t('Mutes and the lock switch for this event\'s wall')
            "
        >
            <Link
                :href="showEvent(eventId).url"
                class="text-sm text-text-muted hover:text-text"
            >
                {{ $t('Dashboard') }}
            </Link>
        </AdminPageHeader>

        <p v-if="room === null" class="text-sm text-text-muted" role="status">
            {{
                $t(
                    "Nobody has opened this event's wall yet. It appears here once the first admitted participant does.",
                )
            }}
        </p>

        <template v-else>
            <InputError :message="errors.reason" />

            <Card class="border-border bg-surface">
                <CardHeader
                    ><CardTitle>{{ $t('Wall status') }}</CardTitle></CardHeader
                >
                <CardContent class="flex flex-wrap items-center gap-3">
                    <template v-if="room.closedAt">
                        <Badge variant="secondary">{{ $t('Closed') }}</Badge>
                        <span class="text-sm text-text-muted">
                            {{
                                $t(
                                    'The event has concluded (:date); the wall is read-only for good.',
                                    { date: formatDateTime(room.closedAt) },
                                )
                            }}
                        </span>
                    </template>
                    <template v-else-if="room.lockedAt">
                        <Badge variant="destructive">{{
                            $t('Posting locked')
                        }}</Badge>
                        <span class="text-sm text-text-muted">
                            {{
                                $t('Since :date', {
                                    date: formatDateTime(room.lockedAt),
                                })
                            }}<template v-if="room.lockedReason"
                                >: {{ room.lockedReason }}</template
                            >
                        </span>
                        <Button size="sm" variant="secondary" @click="unlock">
                            {{ $t('Unlock the wall') }}
                        </Button>
                    </template>
                    <template v-else>
                        <Badge>{{ $t('Open') }}</Badge>
                        <Button size="sm" variant="secondary" @click="lock">
                            {{ $t('Lock the wall') }}
                        </Button>
                    </template>
                </CardContent>
            </Card>

            <MuteForm
                v-if="muteTarget"
                :key="muteTarget.userId"
                :event-id="eventId"
                :target="muteTarget"
                :max-length="desk.muteReasonMaxLength"
                @close="muteTarget = null"
            />

            <p class="text-sm text-text-muted">
                {{ $t('Reports on this wall are in the moderation queue.') }}
                <Link :href="desk.moderationUrl" class="text-accent underline">
                    {{ $t('Open the queue') }}
                </Link>
            </p>

            <Card class="border-border bg-surface">
                <CardHeader
                    ><CardTitle>{{ $t('Muted') }}</CardTitle></CardHeader
                >
                <CardContent class="flex flex-col gap-3">
                    <p
                        v-if="desk.mutes.length === 0"
                        class="text-sm text-text-muted"
                    >
                        {{ $t('Nobody is muted.') }}
                    </p>
                    <div
                        v-for="mute in desk.mutes"
                        :key="mute.userId"
                        class="flex flex-wrap items-center gap-3 text-sm"
                    >
                        <span class="font-medium text-text">{{
                            personLabel(mute.displayName, mute.username)
                        }}</span>
                        <span class="text-text-muted">
                            {{ mute.reason }} ·
                            <template v-if="mute.expiresAt">{{
                                $t('until :date', {
                                    date: formatDateTime(mute.expiresAt),
                                })
                            }}</template>
                            <template v-else>{{
                                $t('for the rest of the event')
                            }}</template>
                        </span>
                        <Button
                            size="sm"
                            variant="ghost"
                            class="ml-auto"
                            @click="unmute(mute.userId)"
                        >
                            {{ $t('Lift mute') }}
                        </Button>
                    </div>
                </CardContent>
            </Card>

            <Card class="border-border bg-surface">
                <CardHeader
                    ><CardTitle>{{ $t('Latest lines') }}</CardTitle></CardHeader
                >
                <CardContent class="flex flex-col gap-3">
                    <p
                        v-if="desk.lines.length === 0"
                        class="text-sm text-text-muted"
                    >
                        {{ $t('Nothing said yet.') }}
                    </p>
                    <div
                        v-for="line in desk.lines"
                        :key="line.id"
                        class="flex flex-wrap items-start gap-3 text-sm"
                    >
                        <span class="shrink-0 text-xs text-text-muted">{{
                            formatDateTime(line.postedAt)
                        }}</span>
                        <span class="font-medium text-text">{{
                            personLabel(line.authorDisplayName, line.username)
                        }}</span>
                        <span
                            class="min-w-0 flex-1 break-words"
                            :class="
                                line.removedAt
                                    ? 'text-text-muted line-through'
                                    : 'text-text'
                            "
                        >
                            {{ line.body }}
                            <template v-if="line.removedAt">
                                {{
                                    $t('(removed: :reason)', {
                                        reason: line.removedReason ?? '',
                                    })
                                }}</template
                            >
                        </span>
                        <div class="flex gap-2">
                            <Button
                                v-if="!line.removedAt"
                                size="sm"
                                variant="ghost"
                                @click="removeLine(line.id)"
                            >
                                {{ $t('Remove') }}
                            </Button>
                            <Button
                                v-if="line.authorUserId !== null"
                                size="sm"
                                variant="ghost"
                                @click="
                                    openMute(
                                        line.authorUserId,
                                        line.authorDisplayName,
                                        line.username,
                                    )
                                "
                            >
                                {{ $t('Mute') }}
                            </Button>
                        </div>
                    </div>
                </CardContent>
            </Card>
        </template>
    </div>
</template>
