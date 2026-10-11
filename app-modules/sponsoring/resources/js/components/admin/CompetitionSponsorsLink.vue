<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Handshake } from '@lucide/vue';
import { Button } from '@/components/ui/button';

/**
 * Sponsoring's contribution to the competition editor's header
 * (`competition.admin.edit`, competition sponsors and prizes design §4): a
 * link to Competition › Sponsors with the number chosen. Nothing without a
 * URL — no capability, or a competition Sponsoring has not heard of yet.
 */
const props = defineProps<{
    url: string | null;
    count: number;
}>();
</script>

<template>
    <Button v-if="props.url" variant="outline" as-child>
        <Link :href="props.url">
            <Handshake class="size-4" />
            {{ $t('Sponsors (:count)', { count: String(props.count) }) }}
        </Link>
    </Button>
</template>
