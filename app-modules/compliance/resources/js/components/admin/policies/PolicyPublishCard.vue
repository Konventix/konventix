<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDateTime, withZoneName } from '@/lib/datetime';
import { publish as publishVersion } from '@/routes/admin/policy-versions';

const props = defineProps<{
    selected: Konventix.Compliance.Data.PolicyVersionEditData | null;
}>();

/**
 * Publishing takes the date *stored* on the draft, never the unsaved field:
 * publishing already takes the stored text, and sending an edited date with it
 * published a version under a date that was never saved anywhere.
 */
function publish(): void {
    if (props.selected === null) {
        return;
    }

    router.post(
        publishVersion(props.selected.id).url,
        { effectiveAt: props.selected.effectiveAt },
        { preserveScroll: true },
    );
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Publish') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-3">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'Publishing supersedes the current published version and, for a required policy, asks everyone to agree again. Save the draft first — publishing takes the stored text and the stored date.',
                    )
                }}
            </p>
            <p
                v-if="props.selected?.effectiveAt"
                class="text-sm text-text-muted"
            >
                {{
                    $t(
                        'The text takes effect and is served under its public URL from',
                    )
                }}
                <time
                    class="font-medium text-text"
                    :datetime="props.selected.effectiveAt ?? ''"
                    >{{
                        formatDateTime(props.selected.effectiveAt, withZoneName)
                    }}</time
                >
            </p>
            <p
                v-else
                class="rounded-md bg-warning/10 p-3 text-sm text-warning"
                role="status"
            >
                {{
                    $t(
                        'This draft has no effective date. Set “Effective from” and save the draft — a published text has to say from when it binds.',
                    )
                }}
            </p>
            <Button :disabled="!props.selected?.effectiveAt" @click="publish">
                {{ $t('Publish this version') }}
            </Button>
        </CardContent>
    </Card>
</template>
