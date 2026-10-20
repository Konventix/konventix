<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

/**
 * "How your mail looks" (ADR-0048 point 4), moved out of the mail settings
 * page (#562 D25): the identity a real send resolves, and "Send test mail to
 * me", which the page handles.
 */
defineProps<{ identity: Konventix.Messaging.Data.BrandMailIdentityData }>();

const emit = defineEmits<{ test: [] }>();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('How your mail looks') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <div class="flex items-center gap-3">
                <img
                    v-if="identity.logoUrl"
                    :src="identity.logoUrl"
                    :alt="identity.logoAlt ?? identity.brandName"
                    class="h-10"
                />
                <span v-else class="text-lg font-semibold">{{
                    identity.brandName
                }}</span>
            </div>
            <div class="flex items-center gap-2 text-sm">
                <span
                    class="size-5 shrink-0 rounded-full edge-controls"
                    :style="{ backgroundColor: identity.accentColor }"
                    aria-hidden="true"
                />
                <span class="text-text-muted">{{ $t('Accent colour') }}</span>
                <span class="font-mono">{{ identity.accentColor }}</span>
            </div>
            <p class="text-sm text-text-muted">
                {{ identity.sellerLine }}
            </p>
            <div class="flex gap-3 text-xs">
                <a
                    v-if="identity.imprintUrl"
                    :href="identity.imprintUrl"
                    class="underline-offset-4 hover:underline"
                    >{{ $t('Imprint') }}</a
                >
                <a
                    v-if="identity.privacyUrl"
                    :href="identity.privacyUrl"
                    class="underline-offset-4 hover:underline"
                    >{{ $t('Privacy') }}</a
                >
            </div>
            <div>
                <Button type="button" variant="outline" @click="emit('test')">
                    {{ $t('Send test mail to me') }}
                </Button>
            </div>
        </CardContent>
    </Card>
</template>
