<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { roles as rolesRoute } from '@/routes/admin/api-tokens';

type Row = Konventix.Extensibility.Data.ApiTokenRowData;
// local-type: a role checkbox option, shaped by the page
type RoleOption = { id: string; name: string };

/** The roles of one token; roles the viewer does not hold stay on it, unchanged. */
const props = defineProps<{ row: Row | null; roles: RoleOption[] }>();
const emit = defineEmits<{ close: [] }>();

const rolesForm = useForm<{ roleIds: string[] }>({ roleIds: [] });

watch(
    () => props.row,
    (row) => {
        rolesForm.clearErrors();
        rolesForm.roleIds = [...(row?.roleIds ?? [])];
    },
);

function toggle(id: string, on: boolean | 'indeterminate'): void {
    const at = rolesForm.roleIds.indexOf(id);

    if (on === true && at === -1) {
        rolesForm.roleIds.push(id);
    } else if (on !== true && at !== -1) {
        rolesForm.roleIds.splice(at, 1);
    }
}

/** Roles on the token that the viewer cannot hand out: shown, kept, not editable. */
function unheldRoles(row: Row): RoleOption[] {
    const held = new Set(props.roles.map((role) => role.id));

    return row.roleIds
        .map((id, at) => ({ id, name: row.roles[at] }))
        .filter((role) => !held.has(role.id));
}

function saveRoles(): void {
    if (props.row === null) {
        return;
    }

    rolesForm.put(rolesRoute({ token: props.row.id }).url, {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
}
</script>

<template>
    <Dialog
        :open="row !== null"
        @update:open="(open: boolean) => !open && emit('close')"
    >
        <DialogContent v-if="row">
            <DialogHeader>
                <DialogTitle>
                    {{ $t('Roles of :token', { token: row.name }) }}
                </DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'The token acts with exactly these roles from its next request.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <div class="grid gap-2">
                <div
                    v-for="role in roles"
                    :key="role.id"
                    class="flex items-center gap-3"
                >
                    <Checkbox
                        :id="`change-role-${role.id}`"
                        :model-value="rolesForm.roleIds.includes(role.id)"
                        @update:model-value="(on) => toggle(role.id, on)"
                    />
                    <Label :for="`change-role-${role.id}`">{{
                        role.name
                    }}</Label>
                </div>
                <div
                    v-for="role in unheldRoles(row)"
                    :key="role.id"
                    class="flex items-center gap-3"
                >
                    <Checkbox
                        :id="`kept-role-${role.id}`"
                        :model-value="true"
                        disabled
                    />
                    <Label :for="`kept-role-${role.id}`">{{ role.name }}</Label>
                </div>
                <p
                    v-if="unheldRoles(row).length > 0"
                    class="text-xs text-text-muted"
                >
                    {{
                        $t(
                            'Roles you do not hold yourself stay on the token; only someone who holds them can change them.',
                        )
                    }}
                </p>
                <InputError :message="rolesForm.errors.roleIds" />
            </div>
            <div class="flex items-center gap-3">
                <Button
                    type="button"
                    variant="secondary"
                    :disabled="rolesForm.processing"
                    @click="emit('close')"
                >
                    {{ $t('Cancel') }}
                </Button>
                <Button
                    type="button"
                    :disabled="rolesForm.processing"
                    @click="saveRoles"
                >
                    {{ $t('Save changes') }}
                </Button>
            </div>
        </DialogContent>
    </Dialog>
</template>
