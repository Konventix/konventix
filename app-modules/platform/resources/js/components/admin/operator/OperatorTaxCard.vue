<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/** One card of the operator settings; edits the page's own form. */
const props = defineProps<{
    form: InertiaForm<{
        vatId: string;
        taxNumber: string;
        smallBusinessScheme: boolean;
    }>;
}>();

const form = props.form;
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Tax') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="grid gap-2">
                <Label for="vatId">{{ $t('VAT identification number') }}</Label>
                <Input id="vatId" v-model="form.vatId" />
                <InputError :message="form.errors.vatId" />
            </div>

            <div class="grid gap-2">
                <Label for="taxNumber">{{ $t('Tax number') }}</Label>
                <Input id="taxNumber" v-model="form.taxNumber" />
                <InputError :message="form.errors.taxNumber" />
            </div>

            <div class="flex items-start gap-3 sm:col-span-2">
                <Checkbox
                    id="smallBusinessScheme"
                    v-model="form.smallBusinessScheme"
                />
                <div class="grid gap-1">
                    <Label for="smallBusinessScheme">
                        {{ $t('Small-business scheme (§19 UStG)') }}
                    </Label>
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'No VAT is shown on invoices, and each carries the §19 note instead. This is an operator-level election in law, so it applies to every brand.',
                            )
                        }}
                    </p>
                </div>
                <InputError :message="form.errors.smallBusinessScheme" />
            </div>
        </CardContent>
    </Card>
</template>
