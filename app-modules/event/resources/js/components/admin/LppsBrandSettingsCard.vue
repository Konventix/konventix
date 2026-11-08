<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedChanges } from '@/composables/useUnsavedChanges';
import { update } from '@/routes/admin/brands/lpps-settings';

/**
 * The brand's LAN directory settings (D-PUB-02, #757): the switch that makes
 * `/.well-known/lan-party.json` answer on the brand's host, and the Steam
 * group and Discord invite the document's organisation carries. A card on the
 * brand edit page, contributed through `BrandSettingsCard` and shown only to
 * a viewer who may save it. Off until switched on; then every published event
 * is listed unless it is marked "not listed" on the event.
 */
const props = defineProps<{
    brandId: string;
    settings: Konventix.Event.Data.LppsBrandSettingsData;
}>();

const form = useForm({ ...props.settings });

useUnsavedChanges(() => form.isDirty);

function submit(): void {
    form.put(update(props.brandId).url, { preserveScroll: true });
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('LAN directories') }}</CardTitle>
        </CardHeader>
        <CardContent>
            <form class="flex flex-col gap-4" @submit.prevent="submit">
                <div class="grid gap-2">
                    <label
                        class="flex items-start gap-2 text-sm"
                        :for="`lpps-enabled-${props.brandId}`"
                    >
                        <input
                            :id="`lpps-enabled-${props.brandId}`"
                            v-model="form.enabled"
                            type="checkbox"
                            class="mt-1 size-4 accent-accent"
                        />
                        <span>
                            <span class="block">{{
                                $t('Publish for LAN directories')
                            }}</span>
                            <span class="block text-text-muted">{{
                                $t(
                                    "Serves the LAN Party Publishing Standard document at /.well-known/lan-party.json on this brand's host: its published events with dates, venue, capacity and public tickets. An event can opt out in its LAN details. Nothing about people is ever included.",
                                )
                            }}</span>
                        </span>
                    </label>
                    <InputError :message="form.errors.enabled" />
                </div>

                <div class="grid max-w-xl gap-2">
                    <Label :for="`lpps-steam-${props.brandId}`">{{
                        $t('Steam group')
                    }}</Label>
                    <Input
                        :id="`lpps-steam-${props.brandId}`"
                        v-model="form.steamGroupUrl"
                        type="url"
                    />
                    <InputError :message="form.errors.steamGroupUrl" />
                </div>

                <div class="grid max-w-xl gap-2">
                    <Label :for="`lpps-discord-${props.brandId}`">{{
                        $t('Discord invite')
                    }}</Label>
                    <Input
                        :id="`lpps-discord-${props.brandId}`"
                        v-model="form.discordInviteUrl"
                        type="url"
                    />
                    <InputError :message="form.errors.discordInviteUrl" />
                </div>

                <div class="flex items-center gap-3">
                    <Button
                        type="submit"
                        variant="outline"
                        :disabled="form.processing"
                    >
                        {{ $t('Save LAN directory settings') }}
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
