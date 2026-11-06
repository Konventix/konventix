<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { X } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { issue as issueCodes } from '@/routes/admin/coupons/codes';
import CouponRecipientSearch from './CouponRecipientSearch.vue';
import type { RecipientHit } from './CouponRecipientSearch.vue';

/**
 * Personal codes: issued to accounts found by search, pasted addresses or
 * everyone belonging to an event. Issuing runs in the background.
 */
const props = defineProps<{
    couponId: string;
    events: { id: string; name: string }[];
}>();

const picked = ref<RecipientHit[]>([]);
const issue = useForm({
    userIds: [] as string[],
    emails: '',
    eventIds: [] as string[],
    notify: false,
});

function pick(hit: RecipientHit): void {
    if (!picked.value.some((p) => p.id === hit.id)) {
        picked.value = [...picked.value, hit];
    }
}

function unpick(id: string): void {
    picked.value = picked.value.filter((p) => p.id !== id);
}

function toggleEvent(id: string, on: boolean): void {
    issue.eventIds = on
        ? [...issue.eventIds, id]
        : issue.eventIds.filter((e) => e !== id);
}

function issueCodesNow(): void {
    issue
        .transform((data) => ({
            ...data,
            userIds: picked.value.map((p) => p.id),
        }))
        .post(issueCodes(props.couponId).url, {
            preserveScroll: true,
            onSuccess: () => {
                issue.reset();
                picked.value = [];
            },
        });
}

const recipientsError = computed(
    () => (issue.errors as Record<string, string>).recipients,
);
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Personal codes') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <form class="flex flex-col gap-4" @submit.prevent="issueCodesNow">
                <p class="text-sm text-text-muted">
                    {{
                        $t(
                            'Each person gets a code of their own, bound to their account. Only issue to past customers or people who agreed to hear from you.',
                        )
                    }}
                </p>
                <div class="grid gap-2">
                    <Label for="issue-search">{{ $t('Accounts') }}</Label>
                    <CouponRecipientSearch
                        id="issue-search"
                        :coupon-id="props.couponId"
                        @pick="pick"
                    />
                    <ul v-if="picked.length > 0" class="flex flex-wrap gap-2">
                        <li
                            v-for="person in picked"
                            :key="person.id"
                            class="flex items-center gap-2 rounded-full border border-border bg-surface-raised px-3 py-1 text-sm"
                        >
                            {{ person.name }}
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                class="size-5"
                                @click="unpick(person.id)"
                            >
                                <X class="size-3" />
                                <span class="sr-only">{{
                                    $t('Remove :name', {
                                        name: person.name,
                                    })
                                }}</span>
                            </Button>
                        </li>
                    </ul>
                </div>
                <div class="grid gap-2">
                    <Label for="issue-emails">{{
                        $t('E-mail addresses')
                    }}</Label>
                    <Textarea
                        id="issue-emails"
                        v-model="issue.emails"
                        rows="4"
                    />
                    <p class="text-xs text-text-muted">
                        {{
                            $t(
                                'One per line or separated by commas. Addresses without an account are listed afterwards, not invited.',
                            )
                        }}
                    </p>
                </div>
                <fieldset v-if="props.events.length > 0" class="grid gap-2">
                    <legend class="text-sm font-medium">
                        {{ $t('Everyone who belongs to') }}
                    </legend>
                    <label
                        v-for="event in props.events"
                        :key="event.id"
                        class="flex items-center gap-2 text-sm"
                    >
                        <Checkbox
                            :model-value="issue.eventIds.includes(event.id)"
                            @update:model-value="
                                (value: boolean | 'indeterminate') =>
                                    toggleEvent(event.id, value === true)
                            "
                        />
                        {{ event.name }}
                    </label>
                </fieldset>
                <label class="flex items-center gap-2 text-sm">
                    <Checkbox
                        :model-value="issue.notify"
                        @update:model-value="
                            (value: boolean | 'indeterminate') =>
                                (issue.notify = value === true)
                        "
                    />
                    {{ $t('Notify recipients') }}
                </label>
                <InputError :message="recipientsError" />
                <div>
                    <Button type="submit" :disabled="issue.processing">{{
                        $t('Issue codes')
                    }}</Button>
                </div>
            </form>
        </CardContent>
    </Card>
</template>
