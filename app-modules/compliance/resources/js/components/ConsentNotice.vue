<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { dismiss as dismissNotice } from '@/routes/consents/notice';

/**
 * The non-blocking notice after login that a required text is waiting for consent (#380).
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

function dismiss(): void {
    router.post(dismissNotice().url, {}, { preserveScroll: true });
}
</script>

<template>
    <div
        v-if="notice"
        role="status"
        class="flex flex-wrap items-center justify-center gap-x-3 gap-y-2 bg-warning px-4 py-2 text-center text-sm text-warning-contrast print:hidden"
    >
        <span>{{ $t('Please read and confirm: :titles', { titles }) }}</span>
        <!-- Inverted against the banner: the outline variant paints the page
             background but inherits the banner's light text, which left the
             label white on white. -->
        <Button
            as-child
            size="sm"
            class="bg-warning-contrast text-warning hover:bg-warning-contrast/85 hover:text-warning"
        >
            <Link :href="notice.url">{{ $t('Read and agree') }}</Link>
        </Button>
        <Button
            type="button"
            size="sm"
            variant="ghost"
            class="hover:bg-warning-contrast/15 hover:text-warning-contrast"
            @click="dismiss"
        >
            {{ $t('Later') }}
        </Button>
    </div>
</template>
