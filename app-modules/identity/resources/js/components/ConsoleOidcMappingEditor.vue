<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Plus, Trash2 } from '@lucide/vue';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { update as updateMappings } from '@/routes/admin/settings/console-sso/mappings';
import { roleOptionLabel } from '../lib/consoleOidc';

/**
 * The group → role mapping (#534 spec §5): each row grants one console role
 * to everyone the identity provider puts in the group. A brand role brings
 * its brand along (R2). Saved as a whole; the page's unsaved-changes guard
 * reads `isDirty` through `defineExpose`.
 */
const props = defineProps<{
    mappings: Konventix.Identity.Data.ConsoleOidcRoleMappingData[];
    roles: Konventix.Identity.Data.ConsoleOidcRoleOptionData[];
}>();

const form = useForm({
    mappings: props.mappings.map((row) => ({
        group: row.group,
        roleId: row.roleId,
    })),
});

defineExpose({ isDirty: computed(() => form.isDirty) });

function addRow(): void {
    form.mappings.push({ group: '', roleId: '' });
}

function removeRow(index: number): void {
    form.mappings.splice(index, 1);
}

function rowError(
    index: number,
    field: 'group' | 'roleId',
): string | undefined {
    return (form.errors as Record<string, string | undefined>)[
        `mappings.${index}.${field}`
    ];
}

const incomplete = computed(() =>
    form.mappings.some((row) => row.roleId === ''),
);

function submit(): void {
    if (incomplete.value) {
        return;
    }

    form.put(updateMappings().url, {
        preserveScroll: true,
        onSuccess: () => form.defaults(),
    });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Group to role mapping') }}</CardTitle>
            <CardDescription>
                {{
                    $t(
                        'Each row grants a console role to everyone the identity provider puts in the group. Group names must match exactly.',
                    )
                }}
            </CardDescription>
        </CardHeader>
        <CardContent>
            <form class="grid gap-4" novalidate @submit.prevent="submit">
                <p
                    v-if="form.mappings.length === 0"
                    class="text-sm text-text-muted"
                    data-test="console-oidc-no-mapping"
                >
                    {{
                        $t(
                            'No mapping yet: nobody gets console access through single sign-on.',
                        )
                    }}
                </p>

                <div
                    v-for="(row, index) in form.mappings"
                    :key="index"
                    class="grid gap-2 sm:grid-cols-[1fr_1fr_auto] sm:items-start"
                    data-test="console-oidc-mapping-row"
                >
                    <div class="grid gap-1">
                        <Label :for="`mapping-group-${index}`">{{
                            $t('Group')
                        }}</Label>
                        <Input
                            :id="`mapping-group-${index}`"
                            v-model="row.group"
                        />
                        <InputError :message="rowError(index, 'group')" />
                    </div>
                    <div class="grid gap-1">
                        <Label :for="`mapping-role-${index}`">{{
                            $t('Role')
                        }}</Label>
                        <NativeSelect
                            :id="`mapping-role-${index}`"
                            v-model="row.roleId"
                        >
                            <option v-if="row.roleId === ''" value="" disabled>
                                {{ $t('Choose a role') }}
                            </option>
                            <option
                                v-for="role in roles"
                                :key="role.id"
                                :value="role.id"
                            >
                                {{ roleOptionLabel(role) }}
                            </option>
                        </NativeSelect>
                        <InputError :message="rowError(index, 'roleId')" />
                    </div>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        class="sm:mt-6"
                        :aria-label="
                            $t('Remove row :number', {
                                number: String(index + 1),
                            })
                        "
                        @click="removeRow(index)"
                    >
                        <Trash2 class="size-4" aria-hidden="true" />
                    </Button>
                </div>

                <div class="flex flex-wrap items-center gap-4">
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="roles.length === 0"
                        @click="addRow"
                    >
                        <Plus class="size-4" aria-hidden="true" />
                        {{ $t('Add row') }}
                    </Button>
                    <Button
                        type="submit"
                        :disabled="form.processing || incomplete"
                    >
                        {{ $t('Save mapping') }}
                    </Button>
                    <p
                        v-if="form.isDirty"
                        class="text-sm text-warning"
                        role="status"
                    >
                        {{ $t('Unsaved changes') }}
                    </p>
                </div>
            </form>
        </CardContent>
    </Card>
</template>
