<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatCalendarDate } from '@/lib/datetime';

/** The brands this person has touched and the roles they hold. */
defineProps<{
    memberships: Konventix.Identity.Data.UserMembershipLineData[];
    roles: Konventix.Identity.Data.UserRoleLineData[];
}>();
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
                    {{ $t('No roles — assign them on the Roles page.') }}
                </p>
                <div v-else class="mt-1 flex flex-wrap gap-2">
                    <Badge
                        v-for="role in roles"
                        :key="`${role.brand}-${role.name}`"
                        variant="secondary"
                    >
                        {{ role.name }} · {{ role.brand }}
                    </Badge>
                </div>
            </div>
        </CardContent>
    </Card>
</template>
