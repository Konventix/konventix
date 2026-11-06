<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Check, Copy } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';

/** The freshly issued secret, shown once. */
defineProps<{ secret: string }>();

const copied = defineModel<boolean>('copied', { required: true });

/** Drops the secret from the page as well as from the screen. */
function dismissSecret(): void {
    router.reload({ only: ['issuedSecret'] });
}

async function copySecret(text: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = true;
    } catch {
        copied.value = false;
    }
}
</script>

<template>
    <Card data-test="issued-secret">
        <CardHeader>
            <CardTitle>{{ $t('Your new token') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid max-w-3xl gap-3">
            <p class="text-sm text-warning" role="status">
                {{ $t('This secret is shown once. Store it now.') }}
            </p>
            <Input
                :model-value="secret"
                readonly
                :aria-label="$t('Token secret')"
                class="font-mono text-xs"
                @focus="($event.target as HTMLInputElement).select()"
            />
            <div class="flex items-center gap-3">
                <Button
                    type="button"
                    variant="secondary"
                    @click="copySecret(secret)"
                >
                    <component :is="copied ? Check : Copy" class="size-4" />
                    {{ copied ? $t('Copied') : $t('Copy') }}
                </Button>
                <Button type="button" @click="dismissSecret">
                    {{ $t('Done') }}
                </Button>
            </div>
        </CardContent>
    </Card>
</template>
