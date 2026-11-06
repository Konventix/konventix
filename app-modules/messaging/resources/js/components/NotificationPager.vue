<script setup lang="ts">
import { Button } from '@/components/ui/button';

/**
 * Previous / next strip under the notification inbox. It shows one page of
 * the paginator and says which page was asked for; the page makes the visit.
 */
defineProps<{
    currentPage: number;
    lastPage: number;
    from: number | null;
    to: number | null;
    total: number;
}>();

defineEmits<{ page: [page: number] }>();
</script>

<template>
    <nav
        class="flex items-center justify-between"
        :aria-label="$t('Notification pages')"
    >
        <Button
            variant="outline"
            size="sm"
            :disabled="currentPage <= 1"
            @click="$emit('page', currentPage - 1)"
        >
            {{ $t('Previous') }}
        </Button>
        <span class="text-sm text-text-muted">
            {{
                $t('Showing :from–:to of :total', {
                    from: String(from ?? 0),
                    to: String(to ?? 0),
                    total: String(total),
                })
            }}
        </span>
        <Button
            variant="outline"
            size="sm"
            :disabled="currentPage >= lastPage"
            @click="$emit('page', currentPage + 1)"
        >
            {{ $t('Next') }}
        </Button>
    </nav>
</template>
