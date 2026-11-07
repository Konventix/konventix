<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import ModerationController from '@/actions/Konventix/Community/Http/Controllers/ModerationController';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDateTime } from '@/lib/datetime';
/**
 * The wall's switch: open, locked (with the reason the desk gave) or closed
 * for good. A lock asks for its note in a prompt, as the programme editor's
 * cancel does.
 */
const props = defineProps<{
    eventId: string;
    room: NonNullable<Konventix.Community.Data.ShoutboxModerationData['room']>;
}>();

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
        ModerationController.lock(props.eventId).url,
        { reason: reason === '' ? null : reason },
        { preserveScroll: true },
    );
}

function unlock(): void {
    router.delete(ModerationController.unlock(props.eventId).url, {
        preserveScroll: true,
    });
}
</script>

<template>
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
                <Badge variant="destructive">{{ $t('Posting locked') }}</Badge>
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
</template>
