<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { index as consoleSearch } from '@/routes/admin/search';

/**
 * #800: how much this person has done on the platform, as counts from the
 * modules that own the records and only within the viewer's reach. The link
 * opens the console search on their username, which finds the records
 * across events.
 */
defineProps<{
    lines: Konventix.Platform.Data.AccountFootprintLine[];
    username: string | null;
}>();
</script>

<template>
    <Card v-if="lines.length > 0">
        <CardHeader>
            <CardTitle>{{ $t('What this person has done') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-3 text-sm">
            <ul class="flex flex-col gap-1">
                <li
                    v-for="line in lines"
                    :key="line.key"
                    class="flex justify-between"
                >
                    <span>{{ line.label }}</span>
                    <span class="tabular-nums">{{ line.count }}</span>
                </li>
            </ul>
            <Link
                v-if="username"
                :href="consoleSearch({ query: { q: username } }).url"
                class="text-text-muted underline"
            >
                {{ $t('Find their records in the console search') }}
            </Link>
        </CardContent>
    </Card>
</template>
