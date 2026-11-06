<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { trans, transChoice } from 'laravel-vue-i18n';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useConfirm } from '@/composables/useConfirm';
import { destroy as destroySponsor } from '@/routes/admin/sponsors';
/**
 * Where the sponsor is used, and the delete button. A sponsor that an event,
 * a competition, a prize or a page block still uses cannot be deleted.
 */
const props = defineProps<{
    sponsor: Konventix.Sponsoring.Data.SponsorEditData;
}>();

const deleteError = ref<string | null>(null);

const ask = useConfirm();

async function destroy(): Promise<void> {
    if (
        !(await ask({
            title: trans('Delete this sponsor? This cannot be undone.'),
            confirmLabel: trans('Delete'),
            destructive: true,
        }))
    ) {
        return;
    }

    deleteError.value = null;

    router.delete(destroySponsor(props.sponsor.id).url, {
        preserveScroll: true,
        onError: (errors) => {
            deleteError.value = errors.sponsor ?? null;
        },
    });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Delete') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid gap-3">
            <p class="text-sm text-text-muted">
                {{
                    transChoice(
                        '{1} Chosen for :count event|[0,*] Chosen for :count events',
                        sponsor.eventCount,
                    )
                }}
            </p>
            <p class="text-sm text-text-muted">
                {{
                    transChoice(
                        '{1} Chosen for :count competition|[0,*] Chosen for :count competitions',
                        sponsor.competitionCount,
                    )
                }}
            </p>
            <p
                v-for="usage in sponsor.usages"
                :key="usage.label"
                class="text-sm text-text-muted"
            >
                {{ transChoice(usage.label, usage.count) }}
            </p>
            <p class="text-sm text-text-muted">
                {{
                    transChoice(
                        '{1} Used on :count page|[0,*] Used on :count pages',
                        sponsor.pageCount,
                    )
                }}
            </p>
            <p class="text-xs text-text-muted">
                {{
                    $t(
                        'A sponsor that an event, a competition, a prize or a page block still uses cannot be deleted — deactivate it instead.',
                    )
                }}
            </p>
            <Button type="button" variant="destructive" @click="destroy">
                <Trash2 class="size-4" />
                {{ $t('Delete') }}
            </Button>
            <InputError :message="deleteError ?? undefined" />
        </CardContent>
    </Card>
</template>
