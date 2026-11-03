<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { store } from '@/routes/admin/notifications/groups';
import NoticeGroupEditor from './NoticeGroupEditor.vue';

/**
 * Named lists of people that several stages — of every notice type — can
 * share (#649 AP3; Support's escalation groups card).
 */
const props = defineProps<{
    groups: Konventix.Messaging.Data.NoticeGroupData[];
    usage: Record<string, number>;
    type: string | null;
}>();

const form = useForm({ name: '', userIds: [] as string[] });

function create(): void {
    form.post(store({ query: { type: props.type ?? undefined } }).url, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => form.reset(),
    });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Notice groups') }}</CardTitle>
            <CardDescription>{{
                $t('Named lists of people you can use in several stages.')
            }}</CardDescription>
        </CardHeader>
        <CardContent class="flex flex-col gap-4">
            <form class="flex flex-col gap-2" @submit.prevent="create">
                <Label for="new-group-name">{{ $t('Group name') }}</Label>
                <div class="flex flex-wrap items-center gap-2">
                    <Input
                        id="new-group-name"
                        v-model="form.name"
                        class="max-w-sm"
                    />
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Create group') }}
                    </Button>
                </div>
                <InputError :message="form.errors.name" />
            </form>

            <p v-if="groups.length === 0" class="text-sm text-text-muted">
                {{ $t('No groups yet.') }}
            </p>

            <NoticeGroupEditor
                v-for="group in groups"
                :key="group.id"
                :group="group"
                :used-by="usage[group.id] ?? 0"
                :type="type"
            />
        </CardContent>
    </Card>
</template>
