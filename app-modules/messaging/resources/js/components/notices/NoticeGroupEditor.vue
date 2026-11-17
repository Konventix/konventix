<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { reactive } from 'vue';
import UserSearchCombobox from '@/components/admin/UserSearchCombobox.vue';
import InputError from '@/components/InputError.vue';
import PersonName from '@/components/PersonName.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/composables/useConfirm';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { members as membersRoute } from '@/routes/admin/notifications/chains';
import { destroy, update } from '@/routes/admin/notifications/groups';
import { rememberMember } from './chainStages';
import type { MemberInfoMap } from './chainStages';

/**
 * One notice group (#649 AP3; Support's escalation group editor): its name
 * and members, saved on their own. The chain form of the page keeps its
 * draft while this saves. `type` is the notice type on screen: the access
 * warnings are that type's, and the save returns to it.
 */
const props = defineProps<{
    group: Konventix.Messaging.Data.NoticeGroupData;
    usedBy: number;
    type: string | null;
}>();

const ask = useConfirm();

const form = useForm({
    name: props.group.name,
    userIds: props.group.members.map((member) => member.id),
});

useUnsavedChanges(() => form.isDirty);

const info = reactive<MemberInfoMap>({});

for (const member of props.group.members) {
    info[member.id] = {
        name: member.name,
        email: member.email,
        username: member.username,
        lacksAccess: member.lacksAccess,
    };
}

const searchUrl = (term: string): string =>
    membersRoute({ query: { q: term, type: props.type ?? undefined } }).url;
const back = { query: { type: props.type ?? undefined } };

function addMember(hit: {
    id: string;
    name: string;
    email: string;
    username?: string;
    lacksAccess?: string[];
}): void {
    Object.assign(info, rememberMember(info, hit));

    if (!form.userIds.includes(hit.id)) {
        form.userIds.push(hit.id);
    }
}

function removeMember(userId: string): void {
    form.userIds = form.userIds.filter((id) => id !== userId);
}

function save(): void {
    form.put(update(props.group.id, back).url, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => form.defaults(),
    });
}

async function remove(): Promise<void> {
    const body =
        trans(
            'It is also removed from every stage that uses it, in every notice type.',
        ) +
        (props.usedBy > 0
            ? ' ' +
              trans('Stages of this type using it: :count', {
                  count: String(props.usedBy),
              })
            : '');

    const confirmed = await ask({
        title: trans('Delete the group :name?', { name: props.group.name }),
        body,
        confirmLabel: trans('Delete group'),
        destructive: true,
    });

    if (confirmed) {
        router.delete(destroy(props.group.id, back).url, {
            preserveScroll: true,
            preserveState: true,
        });
    }
}
</script>

<template>
    <form
        class="flex flex-col gap-3 border-t border-border pt-4"
        @submit.prevent="save"
    >
        <div class="grid gap-2">
            <Label :for="`group-name-${group.id}`">{{
                $t('Group name')
            }}</Label>
            <Input :id="`group-name-${group.id}`" v-model="form.name" />
            <InputError :message="form.errors.name" />
        </div>

        <ul class="flex flex-col gap-2">
            <li
                v-for="userId in form.userIds"
                :key="userId"
                class="flex items-start justify-between gap-2"
            >
                <div class="flex min-w-0 flex-col">
                    <span class="truncate">
                        <PersonName
                            :name="info[userId]?.name"
                            :username="info[userId]?.username"
                            :fallback="$t('Deleted account')"
                        />
                    </span>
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
                        $t('Remove :name from group :group', {
                            name: info[userId]?.name ?? $t('Deleted account'),
                            group: group.name,
                        })
                    "
                    @click="removeMember(userId)"
                >
                    <X class="size-4" />
                </Button>
            </li>
        </ul>

        <div class="grid gap-2">
            <Label :for="`group-add-${group.id}`">{{
                $t('Add a person to :group', { group: group.name })
            }}</Label>
            <UserSearchCombobox
                :id="`group-add-${group.id}`"
                :model-value="''"
                :search-url="searchUrl"
                clear-on-pick
                @pick="addMember"
            />
            <InputError :message="form.errors.userIds" />
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <Button type="submit" :disabled="form.processing">
                {{ $t('Save group') }}
            </Button>
            <Button type="button" variant="outline" @click="remove">
                {{ $t('Delete group') }}
            </Button>
            <span
                v-if="form.isDirty"
                role="status"
                class="text-sm text-warning"
                >{{ $t('Unsaved changes') }}</span
            >
        </div>
    </form>
</template>
