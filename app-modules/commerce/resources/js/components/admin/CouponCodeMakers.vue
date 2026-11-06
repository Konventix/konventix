<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Download } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    csv as codesCsv,
    generate as generateCodes,
    store as storeCode,
} from '@/routes/admin/coupons/codes';

/**
 * The two code makers of a coupon's codes page: one shared code with an
 * optional use cap, and a batch of generated single-use codes with their CSV.
 */
const props = defineProps<{ couponId: string }>();

const shared = useForm({ code: '', maxUses: null as number | null });

function addShared(): void {
    shared.post(storeCode(props.couponId).url, {
        preserveScroll: true,
        onSuccess: () => shared.reset(),
    });
}

const generated = useForm({ count: 50 });

function generate(): void {
    generated.post(generateCodes(props.couponId).url, {
        preserveScroll: true,
    });
}
</script>

<template>
    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
        <Card class="min-w-0">
            <CardHeader>
                <CardTitle>{{ $t('Shared code') }}</CardTitle>
            </CardHeader>
            <CardContent>
                <form
                    class="flex flex-wrap items-end gap-3"
                    @submit.prevent="addShared"
                >
                    <div class="grid gap-2">
                        <Label for="shared-code">{{ $t('Code') }}</Label>
                        <Input
                            id="shared-code"
                            v-model="shared.code"
                            class="uppercase"
                        />
                        <InputError :message="shared.errors.code" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="shared-max">{{
                            $t('Uses of this code')
                        }}</Label>
                        <Input
                            id="shared-max"
                            v-model.number="shared.maxUses"
                            type="number"
                            min="1"
                            class="w-28"
                            :placeholder="$t('Unlimited')"
                        />
                        <InputError :message="shared.errors.maxUses" />
                    </div>
                    <Button type="submit" :disabled="shared.processing">{{
                        $t('Add')
                    }}</Button>
                </form>
            </CardContent>
        </Card>

        <Card class="min-w-0">
            <CardHeader>
                <CardTitle>{{ $t('Single-use codes') }}</CardTitle>
            </CardHeader>
            <CardContent class="flex flex-wrap items-end gap-3">
                <form class="flex items-end gap-3" @submit.prevent="generate">
                    <div class="grid gap-2">
                        <Label for="generate-count">{{ $t('How many') }}</Label>
                        <Input
                            id="generate-count"
                            v-model.number="generated.count"
                            type="number"
                            min="1"
                            max="1000"
                            class="w-28"
                        />
                        <InputError :message="generated.errors.count" />
                    </div>
                    <Button type="submit" :disabled="generated.processing">{{
                        $t('Generate')
                    }}</Button>
                </form>
                <Button variant="outline" as-child>
                    <a :href="codesCsv(props.couponId).url">
                        <Download class="size-4" />
                        {{ $t('Export CSV') }}
                    </a>
                </Button>
            </CardContent>
        </Card>
    </div>
</template>
