<script setup lang="ts">
import { Plus, Trash2 } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useFormField } from '@/composables/useFormField';
import { newRole } from '../../lib/roster';
import type { EditableRole } from '../../lib/roster';

/**
 * The roles of a shift in the editor (design §4.2): one row per role with
 * its name, badge role and head count, add and remove. Rows are keyed by a
 * client-side key, not their position, so removing one row does not hand its
 * focus and typed text to the next. The server's refusals arrive under
 * `roles` and `roles.{index}.{field}`; the parent passes them in.
 */
const props = defineProps<{
    /** The form's `scope`, so field ids stay unique per open editor. */
    scope: string;
    errors: Record<string, string | undefined>;
}>();

const roles = defineModel<EditableRole[]>('roles', { required: true });

const rolesField = useFormField('roles', { scope: props.scope });

function roleField(index: number, name: keyof EditableRole) {
    return useFormField(`roles.${index}.${name}`, { scope: props.scope });
}

function addRole(): void {
    roles.value.push(newRole());
}

function removeRole(index: number): void {
    roles.value.splice(index, 1);
}
</script>

<template>
    <fieldset class="flex flex-col gap-3">
        <legend class="mb-2 text-sm font-medium">
            {{ $t('Roles') }}
        </legend>
        <div
            v-for="(role, index) in roles"
            :key="role.key"
            class="grid items-start gap-2 sm:grid-cols-[1fr_1fr_6rem_auto]"
        >
            <div class="grid gap-1">
                <Label :for="roleField(index, 'name').id">
                    {{ $t('Role') }}
                </Label>
                <Input
                    v-model="role.name"
                    v-bind="
                        roleField(index, 'name').inputAttrs(
                            errors[`roles.${index}.name`],
                        )
                    "
                    maxlength="80"
                />
                <InputError
                    :id="roleField(index, 'name').errorId"
                    :message="errors[`roles.${index}.name`]"
                />
            </div>
            <div class="grid gap-1">
                <Label :for="roleField(index, 'admissionRole').id">
                    {{ $t('Badge role') }}
                </Label>
                <Input
                    v-model="role.admissionRole"
                    v-bind="
                        roleField(index, 'admissionRole').inputAttrs(
                            errors[`roles.${index}.admissionRole`],
                        )
                    "
                    maxlength="40"
                />
                <InputError
                    :id="roleField(index, 'admissionRole').errorId"
                    :message="errors[`roles.${index}.admissionRole`]"
                />
            </div>
            <div class="grid gap-1">
                <Label :for="roleField(index, 'requiredHeadcount').id">
                    {{ $t('People') }}
                </Label>
                <Input
                    v-model.number="role.requiredHeadcount"
                    v-bind="
                        roleField(index, 'requiredHeadcount').inputAttrs(
                            errors[`roles.${index}.requiredHeadcount`],
                        )
                    "
                    type="number"
                    min="0"
                    max="500"
                />
                <InputError
                    :id="roleField(index, 'requiredHeadcount').errorId"
                    :message="errors[`roles.${index}.requiredHeadcount`]"
                />
            </div>
            <Button
                type="button"
                variant="ghost"
                size="icon"
                class="mt-6"
                :aria-label="
                    $t('Remove role :name', {
                        name: role.name || String(index + 1),
                    })
                "
                @click="removeRole(index)"
            >
                <Trash2 class="size-4" aria-hidden="true" />
            </Button>
        </div>
        <InputError :id="rolesField.errorId" :message="errors.roles" />
        <div>
            <Button
                type="button"
                variant="outline"
                size="sm"
                :aria-describedby="rolesField.describedBy(errors.roles)"
                @click="addRole"
            >
                <Plus class="size-4" aria-hidden="true" />
                {{ $t('Add role') }}
            </Button>
        </div>
    </fieldset>
</template>
