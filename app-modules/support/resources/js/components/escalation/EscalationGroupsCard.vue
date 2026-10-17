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
import { store } from '@/routes/admin/support/escalation/groups';
import EscalationGroupEditor from './EscalationGroupEditor.vue';

/** Named lists of people that several stages can share. */
defineProps<{
    groups: Konventix.Support.Data.EscalationGroupData[];
    usage: Record<string, number>;
}>();

const emit = defineEmits<{ deleted: [groupId: string] }>();

const form = useForm({ name: '', userIds: [] as string[] });

function create(): void {
    form.post(store().url, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => form.reset(),
    });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Escalation groups') }}</CardTitle>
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

            <EscalationGroupEditor
                v-for="group in groups"
                :key="group.id"
                :group="group"
                :used-by="usage[group.id] ?? 0"
                @deleted="emit('deleted', group.id)"
            />
        </CardContent>
    </Card>
</template>
