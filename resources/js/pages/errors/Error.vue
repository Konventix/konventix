<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';

/**
 * An error answered to an Inertia visit (bootstrap/app.php `withExceptions`).
 * Without it Inertia shows the plain HTML error page inside a modal on top of
 * the page the person was on. Carries what `errors::minimal` carries: the
 * status, the translated title and the correlation ID (ADR-0056) a person
 * can quote. Texts arrive translated from the server, in the request's locale,
 * the same ones the HTML views print.
 */
defineProps<{
    status: number;
    title: string;
    message: string;
    correlationId: string | null;
}>();

function reload(): void {
    window.location.reload();
}
</script>

<template>
    <Head :title="title" />
    <div
        class="mx-auto flex max-w-lg flex-col items-center gap-4 px-6 py-24 text-center"
    >
        <p class="text-5xl font-semibold text-muted-foreground">
            {{ status }}
        </p>
        <h1 class="text-2xl font-semibold">{{ message }}</h1>
        <p v-if="correlationId" class="text-sm text-muted-foreground">
            {{ $t('Reference') }}: <code>{{ correlationId }}</code>
        </p>
        <div class="flex flex-wrap justify-center gap-2">
            <Button as-child>
                <Link href="/">{{ $t('Back to the homepage') }}</Link>
            </Button>
            <Button variant="outline" @click="reload">
                {{ $t('Reload the page') }}
            </Button>
        </div>
    </div>
</template>
