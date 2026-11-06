<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { NativeSelect } from '@/components/ui/native-select';
import { verificationLabel } from '../../lib/labels';
/** How the condition is meant to be checked (D-REG-22: advisory). */
const verification = defineModel<string>('verification', { required: true });

defineProps<{
    options: Record<string, string[]>;
    errors: Partial<Record<string, string>>;
}>();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Verification') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <NativeSelect
                id="condition-verification"
                v-model="verification"
                :aria-label="$t('Verification')"
            >
                <option
                    v-for="value in options.verification"
                    :key="value"
                    :value="value"
                >
                    {{ verificationLabel(value) }}
                </option>
            </NativeSelect>
            <p class="text-sm text-text-muted">
                <template v-if="verification === 'self_declared'">
                    {{
                        $t(
                            'The declaration is the whole check. Nobody asks again.',
                        )
                    }}
                </template>
                <template v-else-if="verification === 'document_at_door'">
                    {{
                        $t(
                            'The door asks for the document named above and records confirmed or refused.',
                        )
                    }}
                </template>
                <template v-else>
                    {{
                        $t(
                            'Advisory only: this fills the “declared” filter on the registrations list as a worklist. It never blocks a confirmation. For a blocking check, set this on the registration type:',
                        )
                    }}
                    <strong>{{ $t('Approval required') }}</strong>
                </template>
            </p>
            <InputError :message="errors.verification" />
        </CardContent>
    </Card>
</template>
