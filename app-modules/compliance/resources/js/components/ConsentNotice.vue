<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';

/**
 * The non-blocking notice after login that a required text changed (#380).
 * Nobody is locked out: "Later" only clears the session flag, and the
 * consent stays outstanding until it is given on the existing required-texts
 * page. Shown from the `consentNotice` shared prop, which the server sets
 * only while the flag is on the session.
 */
const page = usePage();

const notice = computed(
    () =>
        page.props.consentNotice as {
            titles: string[];
            url: string;
        } | null,
);

const titles = computed(() => notice.value?.titles.join(', ') ?? '');
const plural = computed(() => (notice.value?.titles.length ?? 0) > 1);

function dismiss(): void {
    router.post('/consents/notice/dismiss', {}, { preserveScroll: true });
}
</script>

<template>
    <div
        v-if="notice"
        role="status"
        class="flex flex-wrap items-center justify-center gap-x-3 gap-y-2 bg-warning px-4 py-2 text-center text-sm text-warning-contrast print:hidden"
    >
        <span>{{
            plural
                ? $t('We have updated :titles.', { titles })
                : $t('We have updated :title.', { title: titles })
        }}</span>
        <Button as-child size="sm" variant="outline">
            <Link :href="notice.url">{{ $t('Read and agree') }}</Link>
        </Button>
        <Button type="button" size="sm" variant="ghost" @click="dismiss">
            {{ $t('Later') }}
        </Button>
    </div>
</template>
