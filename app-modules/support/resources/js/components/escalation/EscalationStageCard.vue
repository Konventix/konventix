<script setup lang="ts">
import { ArrowDown, ArrowUp, Trash2, X } from '@lucide/vue';
import { computed } from 'vue';
import UserSearchCombobox from '@/components/admin/UserSearchCombobox.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { members as membersRoute } from '@/routes/admin/support/escalation';
import type { StageDraft } from './escalationStages';

/**
 * One stage of the escalation list: its delay, the night pause and the
 * people paged. The page owns the draft; this card only reports changes.
 */
export type MemberInfo = {
    name: string | null;
    email: string | null;
    lacksAccess: string[];
};

const props = defineProps<{
    stage: StageDraft;
    index: number;
    count: number;
    info: Record<string, MemberInfo>;
    min: number;
    max: number;
    delayError?: string;
    membersError?: string;
}>();

const emit = defineEmits<{
    move: [direction: -1 | 1];
    remove: [];
    removeMember: [userId: string];
    addMember: [
        hit: {
            id: string;
            name: string;
            email: string;
            lacksAccess?: string[];
        },
    ];
    'update:delayMinutes': [value: number];
    'update:pauseAtNight': [value: boolean];
}>();

const n = computed(() => props.index + 1);
const searchUrl = (term: string): string =>
    membersRoute({ query: { q: term } }).url;
</script>

<template>
    <Card>
        <CardHeader class="flex flex-row items-center justify-between gap-2">
            <CardTitle>{{
                $t('Stage :n', { n: String(index + 1) })
            }}</CardTitle>
            <div class="flex items-center gap-1">
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    :disabled="index === 0"
                    :aria-label="
                        $t('Move escalation stage :n up', { n: String(n) })
                    "
                    @click="emit('move', -1)"
                >
                    <ArrowUp class="size-4" />
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    :disabled="index === count - 1"
                    :aria-label="
                        $t('Move escalation stage :n down', { n: String(n) })
                    "
                    @click="emit('move', 1)"
                >
                    <ArrowDown class="size-4" />
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    :aria-label="
                        $t('Remove escalation stage :n', { n: String(n) })
                    "
                    @click="emit('remove')"
                >
                    <Trash2 class="size-4" />
                </Button>
            </div>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <div v-if="index === 0" class="text-sm">
                {{ $t('Immediately') }}
            </div>
            <template v-else>
                <div class="grid gap-2">
                    <Label :for="`stage-delay-${stage.key}`">{{
                        $t('Minutes after the previous stage')
                    }}</Label>
                    <Input
                        :id="`stage-delay-${stage.key}`"
                        type="number"
                        :min="min"
                        :max="max"
                        :model-value="stage.delayMinutes"
                        @update:model-value="
                            (value) =>
                                emit('update:delayMinutes', Number(value))
                        "
                    />
                    <InputError :message="delayError" />
                </div>
                <div class="flex items-center gap-2">
                    <Checkbox
                        :id="`stage-pause-${stage.key}`"
                        :model-value="stage.pauseAtNight"
                        @update:model-value="
                            (value: boolean | 'indeterminate') =>
                                emit('update:pauseAtNight', value === true)
                        "
                    />
                    <Label :for="`stage-pause-${stage.key}`">{{
                        $t('Do not count 22:00-08:00')
                    }}</Label>
                </div>
            </template>

            <ul class="flex flex-col gap-2">
                <li
                    v-for="userId in stage.userIds"
                    :key="userId"
                    class="flex items-start justify-between gap-2"
                >
                    <div class="flex min-w-0 flex-col">
                        <span class="truncate">{{
                            info[userId]?.name ?? $t('Deleted account')
                        }}</span>
                        <span
                            v-if="info[userId]?.email"
                            class="truncate text-xs text-text-muted"
                            >{{ info[userId]?.email }}</span
                        >
                        <span
                            v-if="info[userId]?.name == null"
                            class="text-xs text-destructive"
                            >{{
                                $t('Deleted account: remove it before saving.')
                            }}</span
                        >
                        <span
                            v-if="info[userId]?.lacksAccess?.length"
                            class="text-xs text-warning"
                            >{{
                                $t('No access to: :brands', {
                                    brands: info[userId].lacksAccess.join(', '),
                                })
                            }}</span
                        >
                    </div>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :aria-label="
                            $t('Remove :name from stage :n', {
                                name:
                                    info[userId]?.name ?? $t('Deleted account'),
                                n: String(n),
                            })
                        "
                        @click="emit('removeMember', userId)"
                    >
                        <X class="size-4" />
                    </Button>
                </li>
            </ul>

            <div class="grid gap-2">
                <Label :for="`stage-add-${stage.key}`">{{
                    $t('Add a person')
                }}</Label>
                <UserSearchCombobox
                    :id="`stage-add-${stage.key}`"
                    :model-value="''"
                    :search-url="searchUrl"
                    clear-on-pick
                    @pick="(hit) => emit('addMember', hit)"
                />
                <InputError :message="membersError" />
            </div>
        </CardContent>
    </Card>
</template>
