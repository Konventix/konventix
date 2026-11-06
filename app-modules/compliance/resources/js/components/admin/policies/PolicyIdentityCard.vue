<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { update as updatePolicy } from '@/routes/admin/policies';

/** The policy's name and slug. The page owns the form for its dirty guard. */
const props = defineProps<{
    policy: Konventix.Compliance.Data.PolicyEditData;
    checkoutRole: Konventix.Compliance.Data.CheckoutLegalTextRoleData | null;
    checkoutRoles: Konventix.Compliance.Data.CheckoutLegalTextRoleData[];
    policyForm: InertiaForm<{ name: string; slug: string }>;
}>();

/** Same object the page owns: edits land in its form, not in a copy. */
const form = props.policyForm;

function savePolicy(): void {
    form.put(updatePolicy(props.policy.id).url, {
        preserveScroll: true,
    });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Policy') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <form class="flex flex-col gap-4" @submit.prevent="savePolicy">
                <div class="grid gap-2">
                    <Label for="policy-name">{{ $t('Name') }}</Label>
                    <Input
                        id="policy-name"
                        v-model="form.name"
                        :disabled="props.policy.inherited"
                    />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="policy-slug">{{ $t('Slug') }}</Label>
                    <Input
                        id="policy-slug"
                        v-model="form.slug"
                        :disabled="
                            props.policy.slugFrozen || props.policy.inherited
                        "
                    />
                    <p
                        v-if="props.policy.slugFrozen"
                        class="text-xs text-text-muted"
                    >
                        {{
                            $t(
                                'Frozen: a version has been published, and consent records resolve through this URL.',
                            )
                        }}
                    </p>
                    <!--
                        #200: the slug is what the checkout looks
                        for, so the editor says which role this
                        one plays — or that it plays none.
                    -->
                    <p
                        v-if="props.checkoutRole"
                        class="text-xs text-text-muted"
                    >
                        <span class="font-medium text-text">
                            {{
                                $t('Checkout role: :role', {
                                    role: props.checkoutRole.name,
                                })
                            }}
                        </span>
                        {{ props.checkoutRole.description }}
                    </p>
                    <p v-else class="text-xs text-text-muted">
                        {{
                            $t(
                                'The checkout never asks for this text — it resolves only',
                            )
                        }}
                        <code>{{
                            props.checkoutRoles
                                .map((role) => role.slug)
                                .join(', ')
                        }}</code
                        >.
                    </p>
                    <InputError :message="form.errors.slug" />
                </div>
                <div class="flex items-center gap-3">
                    <Button
                        v-if="!props.policy.inherited"
                        type="submit"
                        :disabled="form.processing"
                    >
                        {{ $t('Save') }}
                    </Button>
                    <span
                        v-if="form.isDirty"
                        role="status"
                        class="text-sm text-warning"
                    >
                        {{ $t('Unsaved changes') }}
                    </span>
                </div>
            </form>
        </CardContent>
    </Card>
</template>
