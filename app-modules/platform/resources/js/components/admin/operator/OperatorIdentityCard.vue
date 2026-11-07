<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/** One card of the operator settings; edits the page's own form. */
const props = defineProps<{
    form: InertiaForm<{
        name: string;
        legalName: string;
        contactEmail: string;
    }>;
}>();

const form = props.form;
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Identity') }}</CardTitle>
        </CardHeader>
        <CardContent class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="grid gap-2">
                <Label for="name">{{ $t('Display name') }}</Label>
                <Input id="name" v-model="form.name" required />
                <InputError :message="form.errors.name" />
            </div>

            <div class="grid gap-2">
                <Label for="legalName">{{ $t('Legal name') }}</Label>
                <Input id="legalName" v-model="form.legalName" required />
                <InputError :message="form.errors.legalName" />
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Printed as the seller on every invoice. Settlement is refused for a brand whose operator has none.',
                        )
                    }}
                </p>
            </div>

            <div class="grid gap-2 sm:col-span-2">
                <Label for="contactEmail">{{ $t('Contact address') }}</Label>
                <Input
                    id="contactEmail"
                    v-model="form.contactEmail"
                    type="email"
                />
                <InputError :message="form.errors.contactEmail" />
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'Where operator-facing notices go — a statutory deadline needs one owner, not a distribution list. Also shown publicly as the support address (footer, Reply-To) of every brand without its own.',
                        )
                    }}
                </p>
            </div>
        </CardContent>
    </Card>
</template>
