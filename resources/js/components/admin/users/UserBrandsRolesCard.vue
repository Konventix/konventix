<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { ref } from 'vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useConfirm } from '@/composables/useConfirm';
import { formatCalendarDate } from '@/lib/datetime';
import {
    assign as assignRole,
    revoke as revokeRole,
} from '@/routes/admin/users/roles';

/**
 * The brands this person has touched and the roles they hold (#800: give one
 * and take one away here). The same rules as Konsole › Rollen apply on the
 * server; the select only offers roles the viewer may give.
 */
const props = defineProps<{
    userId: string;
    memberships: Konventix.Identity.Data.UserMembershipLineData[];
    roles: Konventix.Identity.Data.UserRoleLineData[];
    /** `platform.manage-roles`: the buttons below need it. */
    canManageRoles: boolean;
    roleOptions: Konventix.Identity.Data.UserRoleOptionData[];
}>();

const ask = useConfirm();
const chosen = ref('');

function assign(): void {
    if (chosen.value === '') {
        return;
    }

    router.post(
        assignRole(props.userId).url,
        { role_id: chosen.value },
        {
            preserveScroll: true,
            onSuccess: () => {
                chosen.value = '';
            },
        },
    );
}

async function revoke(
    role: Konventix.Identity.Data.UserRoleLineData,
): Promise<void> {
    const confirmed = await ask({
        title: trans('Take the role :role away?', { role: role.name }),
        body: trans('Everything this role grants in :brand is gone for them.', {
            brand: role.brand,
        }),
        confirmLabel: trans('Take role away'),
        destructive: true,
    });

    if (!confirmed) {
        return;
    }

    router.delete(revokeRole({ user: props.userId, role: role.id }).url, {
        preserveScroll: true,
    });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Brands & roles') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <div>
                <span class="text-xs font-medium text-text-muted">{{
                    $t('Member of')
                }}</span>
                <p
                    v-if="memberships.length === 0"
                    class="text-sm text-text-muted"
                >
                    {{ $t('No brand memberships recorded yet.') }}
                </p>
                <ul v-else class="mt-1 flex flex-col gap-1 text-sm">
                    <li
                        v-for="membership in memberships"
                        :key="membership.brand"
                        class="flex justify-between"
                    >
                        <span>{{ membership.brand }}</span>
                        <span class="text-text-muted">
                            {{
                                $t('since :date', {
                                    date: formatCalendarDate(
                                        membership.firstSeenAt,
                                    ),
                                })
                            }}
                        </span>
                    </li>
                </ul>
            </div>
            <div>
                <span class="text-xs font-medium text-text-muted">{{
                    $t('Roles')
                }}</span>
                <p v-if="roles.length === 0" class="text-sm text-text-muted">
                    {{ $t('No roles yet.') }}
                </p>
                <ul v-else class="mt-1 flex flex-wrap gap-2">
                    <li
                        v-for="role in roles"
                        :key="`${role.brand}-${role.name}`"
                        class="flex items-center gap-1"
                    >
                        <Badge variant="secondary">
                            {{ role.name }} · {{ role.brand }}
                        </Badge>
                        <Button
                            v-if="canManageRoles"
                            type="button"
                            variant="ghost"
                            size="sm"
                            data-test="revoke-role"
                            @click="revoke(role)"
                        >
                            {{ $t('Take away') }}
                        </Button>
                    </li>
                </ul>
            </div>
            <form
                v-if="canManageRoles"
                class="flex flex-col gap-2"
                data-test="assign-role"
                @submit.prevent="assign"
            >
                <Label for="assign-role">{{ $t('Give a role') }}</Label>
                <div class="flex flex-wrap gap-2">
                    <NativeSelect id="assign-role" v-model="chosen">
                        <option value="">{{ $t('Choose a role') }}</option>
                        <option
                            v-for="option in roleOptions"
                            :key="option.id"
                            :value="option.id"
                        >
                            {{ option.name }} · {{ option.brand }}
                        </option>
                    </NativeSelect>
                    <Button type="submit" :disabled="chosen === ''">
                        {{ $t('Give role') }}
                    </Button>
                </div>
                <p
                    v-if="roleOptions.length === 0"
                    class="text-xs text-text-muted"
                >
                    {{
                        $t(
                            'There is no role you may give this person. Roles are managed under Roles.',
                        )
                    }}
                </p>
            </form>
        </CardContent>
    </Card>
</template>
