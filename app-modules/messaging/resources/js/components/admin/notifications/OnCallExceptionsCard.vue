<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import UserSearchCombobox from '@/components/admin/UserSearchCombobox.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useConfirm } from '@/composables/useConfirm';
import { formatEventRange } from '@/lib/datetime';
import {
    destroy as destroyOverride,
    store as storeOverride,
} from '@/routes/admin/notifications/on-call/overrides';

/**
 * The on-call exceptions (swap, holiday, event weekend): listed, removed and
 * added one by one. An exception without a person is an explicit gap.
 */
const props = defineProps<{
    overrides: Konventix.Messaging.Data.OnCallOverrideData[];
    zone: string;
    nameOf: (userId: string) => string;
    remember: (hit: {
        id: string;
        name: string;
        email: string;
        lacksAccess?: string[];
    }) => void;
    searchUrl: (term: string) => string;
}>();

const ask = useConfirm();

const exception = useForm<{
    startsAt: string;
    endsAt: string;
    userIds: string[];
    note: string;
}>({ startsAt: '', endsAt: '', userIds: [], note: '' });

function addExceptionMember(hit: {
    id: string;
    name: string;
    email: string;
    lacksAccess?: string[];
}): void {
    props.remember(hit);

    if (!exception.userIds.includes(hit.id)) {
        exception.userIds.push(hit.id);
    }
}

function addException(): void {
    exception.post(storeOverride().url, {
        preserveScroll: true,
        onSuccess: () => exception.reset(),
    });
}

async function removeException(
    override: Konventix.Messaging.Data.OnCallOverrideData,
): Promise<void> {
    const confirmed = await ask({
        title: trans('Remove this exception?'),
        confirmLabel: trans('Remove'),
        destructive: true,
    });

    if (confirmed) {
        router.delete(destroyOverride(override.id).url, {
            preserveScroll: true,
        });
    }
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Exceptions') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-6">
            <p class="text-sm text-text-muted">
                {{
                    $t(
                        'An exception replaces the weekly pattern in its time range: a swap, a holiday, an event weekend. Without a person it is an explicit gap.',
                    )
                }}
            </p>

            <ul
                v-if="overrides.length > 0"
                class="flex flex-col divide-y"
                data-test="on-call-overrides"
            >
                <li
                    v-for="override in overrides"
                    :key="override.id"
                    class="flex items-center justify-between gap-3 py-2 text-sm"
                >
                    <div class="flex min-w-0 flex-col">
                        <span class="font-medium">
                            {{
                                formatEventRange(
                                    override.startsAt,
                                    override.endsAt,
                                    zone,
                                    { zoneHint: false },
                                )
                            }}
                            <span
                                v-if="override.active"
                                class="ml-2 text-xs text-warning"
                                >{{ $t('running now') }}</span
                            >
                        </span>
                        <span class="truncate">
                            {{
                                override.member === null
                                    ? $t('Nobody (a gap)')
                                    : (override.member.name ??
                                      $t('Deleted account'))
                            }}
                            <template v-if="override.note">
                                · {{ override.note }}
                            </template>
                        </span>
                    </div>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        :aria-label="$t('Remove this exception')"
                        @click="removeException(override)"
                    >
                        <X class="size-4" />
                    </Button>
                </li>
            </ul>
            <p v-else class="text-sm">
                {{ $t('No exceptions yet.') }}
            </p>

            <form class="grid max-w-xl gap-4" @submit.prevent="addException">
                <h3 class="text-sm font-medium">
                    {{ $t('Add an exception') }}
                </h3>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div class="grid gap-1">
                        <Label for="exception-start">{{ $t('From') }}</Label>
                        <Input
                            id="exception-start"
                            v-model="exception.startsAt"
                            type="datetime-local"
                            required
                        />
                        <InputError :message="exception.errors.startsAt" />
                    </div>
                    <div class="grid gap-1">
                        <Label for="exception-end">{{ $t('To') }}</Label>
                        <Input
                            id="exception-end"
                            v-model="exception.endsAt"
                            type="datetime-local"
                            required
                        />
                        <InputError :message="exception.errors.endsAt" />
                    </div>
                </div>

                <div class="grid gap-1">
                    <Label for="exception-person">{{
                        $t('Who is on call instead')
                    }}</Label>
                    <ul class="flex flex-col gap-1">
                        <li
                            v-for="userId in exception.userIds"
                            :key="userId"
                            class="flex items-center justify-between gap-2 text-sm"
                        >
                            <span class="truncate">{{ nameOf(userId) }}</span>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                :aria-label="
                                    $t('Remove :name from the exception', {
                                        name: nameOf(userId),
                                    })
                                "
                                @click="
                                    exception.userIds =
                                        exception.userIds.filter(
                                            (id) => id !== userId,
                                        )
                                "
                            >
                                <X class="size-4" />
                            </Button>
                        </li>
                    </ul>
                    <p
                        v-if="exception.userIds.length === 0"
                        class="text-xs text-text-muted"
                    >
                        {{
                            $t(
                                'Nobody picked: nobody is on call in this range.',
                            )
                        }}
                    </p>
                    <UserSearchCombobox
                        id="exception-person"
                        :model-value="''"
                        :search-url="searchUrl"
                        clear-on-pick
                        @pick="addExceptionMember"
                    />
                    <InputError :message="exception.errors.userIds" />
                </div>

                <div class="grid gap-1">
                    <Label for="exception-note">{{ $t('Note') }}</Label>
                    <Input
                        id="exception-note"
                        v-model="exception.note"
                        maxlength="255"
                    />
                    <InputError :message="exception.errors.note" />
                </div>

                <div>
                    <Button type="submit" :disabled="exception.processing">
                        {{ $t('Add the exception') }}
                    </Button>
                </div>
            </form>
        </CardContent>
    </Card>
</template>
