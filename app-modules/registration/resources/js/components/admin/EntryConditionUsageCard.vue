<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { archive as archiveCondition } from '@/routes/admin/entry-conditions';
const props = defineProps<{
    condition: { id: string; archived: boolean; assertions: number };
    types: Konventix.Registration.Data.RegistrationTypeOptionData[];
}>();

function archive(): void {
    router.post(
        archiveCondition(props.condition.id).url,
        {},
        {
            preserveScroll: true,
        },
    );
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Where it is used') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-2">
            <p v-if="types.length === 0" class="text-sm text-text-muted">
                {{ $t('No registration type demands this condition yet.') }}
            </p>
            <ul v-else class="flex flex-col gap-1 text-sm">
                <li v-for="type in types" :key="type.id">
                    {{ type.name }}
                </li>
            </ul>
            <p class="text-xs text-text-muted">
                {{
                    $t(
                        ':count declaration(s) made so far. Archiving keeps every one of them and takes the condition out of the type editor.',
                        {
                            count: String(condition.assertions),
                        },
                    )
                }}
            </p>
            <Button
                v-if="!condition.archived"
                type="button"
                variant="outline"
                @click="archive"
            >
                {{ $t('Archive') }}
            </Button>
        </CardContent>
    </Card>
</template>
