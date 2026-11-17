<script setup lang="ts">
import { ArrowDown, ArrowUp, Trash2, X } from '@lucide/vue';
import { computed } from 'vue';
import UserSearchCombobox from '@/components/admin/UserSearchCombobox.vue';
import InputError from '@/components/InputError.vue';
import PersonName from '@/components/PersonName.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { members as membersRoute } from '@/routes/admin/notifications/chains';
import { reachesNobody } from './chainStages';
import type { StageDraft } from './chainStages';

/**
 * One stage of a notice type's chain (#649 AP3; Support's escalation stage
 * card, generalised): its delay, the night pause, the brands it is limited to
 * (D-NTF-03), whoever is on call (D-NTF-10) and the people, groups and roles
 * paged. The page owns the draft; this card only reports changes.
 */
export type MemberInfo = Pick<
    Konventix.Messaging.Data.ChainMemberData,
    'name' | 'email' | 'lacksAccess'
> & { username?: string | null };

const props = defineProps<{
    stage: StageDraft;
    index: number;
    count: number;
    info: Record<string, MemberInfo>;
    min: number;
    firstMin: number;
    max: number;
    delayError?: string;
    membersError?: string;
    groups: Konventix.Messaging.Data.NoticeGroupData[];
    roles: Konventix.Messaging.Data.ChainRoleData[];
    brands: { id: string; name: string }[];
    type: string;
    groupsError?: string;
    rolesError?: string;
    brandsError?: string;
    targetsError?: string;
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
    addGroup: [id: string];
    removeGroup: [id: string];
    addRole: [key: string];
    removeRole: [key: string];
    'update:delayMinutes': [value: number];
    'update:pauseAtNight': [value: boolean];
    'update:includesOnCall': [value: boolean];
    toggleBrand: [brandId: string];
}>();

const n = computed(() => props.index + 1);
const searchUrl = (term: string): string =>
    membersRoute({ query: { q: term, type: props.type } }).url;

/** A brand is ticked while the stage applies to it; null means every brand. */
const appliesTo = (brandId: string): boolean =>
    props.stage.brandIds === null || props.stage.brandIds.includes(brandId);

const groupOptions = computed(() =>
    props.groups.filter((group) => !props.stage.groupIds.includes(group.id)),
);
const roleOptions = computed(() =>
    props.roles.filter((role) => !props.stage.roleKeys.includes(role.key)),
);
const nobody = computed(() =>
    reachesNobody(props.stage, props.groups, props.roles),
);

/**
 * The picker stays on its placeholder: a pick is reported and the select is
 * put back by hand, because the bound value never changes (so Vue would not
 * touch the DOM).
 */
function pick(event: Event, report: (value: string) => void): void {
    const select = event.target as HTMLSelectElement;
    const value = select.value;

    select.value = '';

    if (value !== '') {
        report(value);
    }
}

const groupOf = (id: string) => props.groups.find((group) => group.id === id);
const roleOf = (key: string) => props.roles.find((role) => role.key === key);
const rawRole = (key: string): string => key.replace(/^(name|default):/, '');
/** The brands a role exists on, and the ones it is missing from, as one line each. */
const brandsWithRole = (key: string): string =>
    roleOf(key)?.presentOn.join(', ') ?? '';
const brandsWithoutRole = (key: string): string =>
    roleOf(key)?.missingOn.join(', ') ?? '';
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
                    :aria-label="$t('Move stage :n up', { n: String(n) })"
                    @click="emit('move', -1)"
                >
                    <ArrowUp class="size-4" />
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    :disabled="index === count - 1"
                    :aria-label="$t('Move stage :n down', { n: String(n) })"
                    @click="emit('move', 1)"
                >
                    <ArrowDown class="size-4" />
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    :aria-label="$t('Remove stage :n', { n: String(n) })"
                    @click="emit('remove')"
                >
                    <Trash2 class="size-4" />
                </Button>
            </div>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <p v-if="nobody" role="status" class="text-sm text-warning">
                {{
                    $t(
                        'This stage notifies nobody. Add a person, group, role or the on-call roster, or remove the stage.',
                    )
                }}
            </p>
            <div class="grid gap-2">
                <Label :for="`stage-delay-${stage.key}`">{{
                    index === 0
                        ? $t('Minutes after the notice was raised')
                        : $t('Minutes after the previous stage')
                }}</Label>
                <Input
                    :id="`stage-delay-${stage.key}`"
                    type="number"
                    :min="index === 0 ? firstMin : min"
                    :max="max"
                    :model-value="stage.delayMinutes"
                    @update:model-value="
                        (value) => emit('update:delayMinutes', Number(value))
                    "
                />
                <p v-if="index === 0" class="text-xs text-text-muted">
                    {{ $t('0 means immediately.') }}
                </p>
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

            <fieldset v-if="brands.length > 1" class="grid gap-2">
                <legend class="text-sm font-medium">{{ $t('Brands') }}</legend>
                <p class="text-xs text-text-muted">
                    {{
                        stage.brandIds === null
                            ? $t('Applies to notices of every brand.')
                            : $t(
                                  'Applies only to notices of the ticked brands; other notices pass over this stage.',
                              )
                    }}
                </p>
                <div
                    v-for="brand in brands"
                    :key="brand.id"
                    class="flex items-center gap-2"
                >
                    <Checkbox
                        :id="`stage-brand-${stage.key}-${brand.id}`"
                        :model-value="appliesTo(brand.id)"
                        @update:model-value="emit('toggleBrand', brand.id)"
                    />
                    <Label :for="`stage-brand-${stage.key}-${brand.id}`">{{
                        brand.name
                    }}</Label>
                </div>
                <InputError :message="brandsError" />
            </fieldset>

            <div class="grid gap-1">
                <div class="flex items-center gap-2">
                    <Checkbox
                        :id="`stage-on-call-${stage.key}`"
                        :model-value="stage.includesOnCall"
                        @update:model-value="
                            (value: boolean | 'indeterminate') =>
                                emit('update:includesOnCall', value === true)
                        "
                    />
                    <Label :for="`stage-on-call-${stage.key}`">{{
                        $t('Whoever is on call')
                    }}</Label>
                </div>
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'When nobody is on call, the stage counts as reached and the next stage follows at once.',
                        )
                    }}
                </p>
            </div>

            <h3 class="text-sm font-medium">{{ $t('People') }}</h3>
            <ul class="flex flex-col gap-2">
                <li
                    v-for="userId in stage.userIds"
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

            <h3 class="text-sm font-medium">{{ $t('Groups') }}</h3>
            <ul class="flex flex-col gap-2">
                <li
                    v-for="groupId in stage.groupIds"
                    :key="groupId"
                    class="flex items-start justify-between gap-2"
                >
                    <div class="flex min-w-0 flex-col">
                        <span class="truncate">{{
                            groupOf(groupId)?.name ?? $t('Deleted group')
                        }}</span>
                        <span
                            v-if="groupOf(groupId)"
                            class="text-xs text-text-muted"
                            >{{
                                $t('People: :count', {
                                    count: String(
                                        groupOf(groupId)?.members.length ?? 0,
                                    ),
                                })
                            }}</span
                        >
                        <span
                            v-if="groupOf(groupId)?.members.length === 0"
                            class="text-xs text-warning"
                            >{{ $t('Empty group') }}</span
                        >
                    </div>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :aria-label="
                            $t('Remove :name from stage :n', {
                                name:
                                    groupOf(groupId)?.name ??
                                    $t('Deleted group'),
                                n: String(n),
                            })
                        "
                        @click="emit('removeGroup', groupId)"
                    >
                        <X class="size-4" />
                    </Button>
                </li>
            </ul>
            <div class="grid gap-2">
                <NativeSelect
                    :id="`stage-group-${stage.key}`"
                    @change="
                        (event: Event) =>
                            pick(event, (id) => emit('addGroup', id))
                    "
                    :aria-label="
                        $t('Add a group to stage :n', { n: String(n) })
                    "
                    :disabled="groupOptions.length === 0"
                >
                    <option value="">{{ $t('Add a group') }}</option>
                    <option
                        v-for="group in groupOptions"
                        :key="group.id"
                        :value="group.id"
                    >
                        {{ group.name }}
                    </option>
                </NativeSelect>
                <InputError :message="groupsError" />
            </div>

            <h3 class="text-sm font-medium">{{ $t('Roles') }}</h3>
            <ul class="flex flex-col gap-2">
                <li
                    v-for="roleKey in stage.roleKeys"
                    :key="roleKey"
                    class="flex items-start justify-between gap-2"
                >
                    <div class="flex min-w-0 flex-col">
                        <span class="truncate">{{
                            roleOf(roleKey)?.label ?? rawRole(roleKey)
                        }}</span>
                        <template v-if="roleOf(roleKey)">
                            <span class="text-xs text-text-muted">{{
                                brandsWithRole(roleKey)
                            }}</span>
                            <span
                                v-if="brandsWithoutRole(roleKey) !== ''"
                                class="text-xs text-warning"
                                >{{
                                    $t('Not on: :brands', {
                                        brands: brandsWithoutRole(roleKey),
                                    })
                                }}</span
                            >
                            <span
                                v-if="roleOf(roleKey)?.lacksAccess.length"
                                class="text-xs text-warning"
                                >{{
                                    $t('No access to: :brands', {
                                        brands:
                                            roleOf(roleKey)?.lacksAccess.join(
                                                ', ',
                                            ) ?? '',
                                    })
                                }}</span
                            >
                            <span
                                v-if="roleOf(roleKey)?.holderCount === 0"
                                class="text-xs text-warning"
                                >{{ $t('Nobody holds this role yet.') }}</span
                            >
                        </template>
                        <span v-else class="text-xs text-destructive">{{
                            $t(
                                'Role no longer exists: remove it before saving.',
                            )
                        }}</span>
                    </div>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :aria-label="
                            $t('Remove :name from stage :n', {
                                name:
                                    roleOf(roleKey)?.label ?? rawRole(roleKey),
                                n: String(n),
                            })
                        "
                        @click="emit('removeRole', roleKey)"
                    >
                        <X class="size-4" />
                    </Button>
                </li>
            </ul>
            <div class="grid gap-2">
                <NativeSelect
                    :id="`stage-role-${stage.key}`"
                    @change="
                        (event: Event) =>
                            pick(event, (key) => emit('addRole', key))
                    "
                    :aria-label="$t('Add a role to stage :n', { n: String(n) })"
                    :disabled="roleOptions.length === 0"
                >
                    <option value="">{{ $t('Add a role') }}</option>
                    <option
                        v-for="role in roleOptions"
                        :key="role.key"
                        :value="role.key"
                    >
                        {{ role.label }}
                    </option>
                </NativeSelect>
                <InputError :message="rolesError" />
            </div>
            <InputError :message="targetsError" />
        </CardContent>
    </Card>
</template>
