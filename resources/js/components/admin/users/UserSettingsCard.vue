<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { update as updateProfileFields } from '@/routes/admin/users/profile-fields';

/**
 * #800: what the person set on their own profile and settings. Read-only
 * until "Edit" (needs `identity.edit-user-profile`), which opens the fields
 * the owner's own profile form validates plus the two preferences. A null
 * language or timezone means the account follows the brand's. Name, address,
 * language and timezone are edited in the account form; the username is the
 * owner's to choose.
 */
const props = defineProps<{
    userId: string;
    profile: Konventix.Identity.Data.UserProfileDetailData;
    settings: Konventix.Identity.Data.UserSettingsDetailData;
    canEdit: boolean;
}>();

const NETWORKS = [
    'steam',
    'discord',
    'twitch',
    'youtube',
    'x',
    'instagram',
    'website',
] as const;

const editing = ref(false);

function linkOf(network: string): string {
    return (
        props.profile.socialLinks.find((link) => link.network === network)
            ?.url ?? ''
    );
}

const form = useForm({
    tagline: props.profile.tagline ?? '',
    statusEmoji: props.profile.statusEmoji ?? '',
    socialLinks: Object.fromEntries(
        NETWORKS.map((network) => [network, linkOf(network)]),
    ) as Record<string, string>,
    visibility: props.profile.profileVisibility,
    listedInAttendees: props.profile.listedInAttendees,
    showSeatPublicly: props.profile.showSeatPublicly,
    emailNotifications: props.settings.emailNotifications,
    consoleShortcuts: props.settings.consoleShortcuts,
});

function submit(): void {
    form.put(updateProfileFields(props.userId).url, {
        preserveScroll: true,
        onSuccess: () => {
            editing.value = false;
        },
    });
}

function cancel(): void {
    form.reset();
    form.clearErrors();
    editing.value = false;
}
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Profile and settings') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4 text-sm">
            <form
                v-if="editing"
                class="flex flex-col gap-4"
                data-test="profile-fields-form"
                @submit.prevent="submit"
            >
                <div class="grid gap-2">
                    <Label for="fields-tagline">{{ $t('Tagline') }}</Label>
                    <Input id="fields-tagline" v-model="form.tagline" />
                    <InputError :message="form.errors.tagline" />
                </div>
                <div class="grid gap-2">
                    <Label for="fields-emoji">{{ $t('Status emoji') }}</Label>
                    <Input id="fields-emoji" v-model="form.statusEmoji" />
                    <InputError :message="form.errors.statusEmoji" />
                </div>
                <div class="grid gap-2">
                    <span class="text-sm font-medium">{{
                        $t('Social links')
                    }}</span>
                    <div
                        v-for="network in NETWORKS"
                        :key="network"
                        class="grid gap-1"
                    >
                        <Label
                            :for="`fields-link-${network}`"
                            class="font-normal"
                            >{{ network }}</Label
                        >
                        <Input
                            :id="`fields-link-${network}`"
                            v-model="form.socialLinks[network]"
                        />
                        <InputError
                            :message="form.errors[`socialLinks.${network}`]"
                        />
                    </div>
                </div>
                <div class="grid gap-2">
                    <Label for="fields-visibility">{{
                        $t('Who can see the profile')
                    }}</Label>
                    <NativeSelect
                        id="fields-visibility"
                        v-model="form.visibility"
                    >
                        <option value="public">
                            {{
                                $t(
                                    'Everyone, including visitors who are not signed in',
                                )
                            }}
                        </option>
                        <option value="internal">
                            {{ $t('Signed-in members of this brand') }}
                        </option>
                        <option value="event">
                            {{ $t('Only people at the same event') }}
                        </option>
                    </NativeSelect>
                    <InputError :message="form.errors.visibility" />
                </div>
                <div
                    v-for="[field, label] in [
                        ['listedInAttendees', $t('Listed in attendee lists')],
                        ['showSeatPublicly', $t('Seat shown publicly')],
                        ['emailNotifications', $t('Email notifications')],
                        ['consoleShortcuts', $t('Console shortcuts')],
                    ] as const"
                    :key="field"
                    class="flex items-center gap-2"
                >
                    <Checkbox
                        :id="`fields-${field}`"
                        :model-value="form[field]"
                        @update:model-value="
                            (value: boolean | 'indeterminate') =>
                                (form[field] = value === true)
                        "
                    />
                    <Label :for="`fields-${field}`" class="font-normal">{{
                        label
                    }}</Label>
                </div>
                <div class="flex items-center gap-3">
                    <Button type="submit" :disabled="form.processing">
                        {{ $t('Save profile') }}
                    </Button>
                    <Button type="button" variant="ghost" @click="cancel">
                        {{ $t('Cancel') }}
                    </Button>
                </div>
            </form>

            <template v-else>
                <dl
                    class="grid grid-cols-[minmax(0,10rem)_1fr] gap-x-4 gap-y-2"
                >
                    <dt class="text-text-muted">{{ $t('Tagline') }}</dt>
                    <dd>{{ props.profile.tagline ?? '—' }}</dd>

                    <dt class="text-text-muted">{{ $t('Status emoji') }}</dt>
                    <dd>{{ props.profile.statusEmoji ?? '—' }}</dd>

                    <dt class="text-text-muted">{{ $t('Social links') }}</dt>
                    <dd>
                        <span v-if="props.profile.socialLinks.length === 0"
                            >—</span
                        >
                        <ul v-else class="flex flex-col gap-1">
                            <li
                                v-for="link in props.profile.socialLinks"
                                :key="link.network"
                            >
                                <span class="text-text-muted"
                                    >{{ link.network }}:</span
                                >
                                {{ link.url }}
                            </li>
                        </ul>
                    </dd>

                    <dt class="text-text-muted">
                        {{ $t('Who can see the profile') }}
                    </dt>
                    <dd>
                        <template
                            v-if="props.profile.profileVisibility === 'public'"
                            >{{
                                $t(
                                    'Everyone, including visitors who are not signed in',
                                )
                            }}</template
                        >
                        <template
                            v-else-if="
                                props.profile.profileVisibility === 'internal'
                            "
                            >{{
                                $t('Signed-in members of this brand')
                            }}</template
                        >
                        <template v-else>{{
                            $t('Only people at the same event')
                        }}</template>
                    </dd>

                    <dt class="text-text-muted">
                        {{ $t('Listed in attendee lists') }}
                    </dt>
                    <dd>
                        {{
                            props.profile.listedInAttendees
                                ? $t('Yes')
                                : $t('No')
                        }}
                    </dd>

                    <dt class="text-text-muted">
                        {{ $t('Seat shown publicly') }}
                    </dt>
                    <dd>
                        {{
                            props.profile.showSeatPublicly
                                ? $t('Yes')
                                : $t('No')
                        }}
                    </dd>

                    <dt class="text-text-muted">{{ $t('Language') }}</dt>
                    <dd>
                        {{ props.settings.locale ?? $t('Follows the brand') }}
                    </dd>

                    <dt class="text-text-muted">{{ $t('Timezone') }}</dt>
                    <dd>
                        {{ props.settings.timezone ?? $t('Follows the event') }}
                    </dd>

                    <dt class="text-text-muted">
                        {{ $t('Email notifications') }}
                    </dt>
                    <dd>
                        <Badge
                            :variant="
                                props.settings.emailNotifications
                                    ? 'secondary'
                                    : 'destructive'
                            "
                        >
                            {{
                                props.settings.emailNotifications
                                    ? $t('On')
                                    : $t('Off')
                            }}
                        </Badge>
                    </dd>

                    <dt class="text-text-muted">
                        {{ $t('Console shortcuts') }}
                    </dt>
                    <dd>
                        {{
                            props.settings.consoleShortcuts
                                ? $t('On')
                                : $t('Off')
                        }}
                    </dd>
                </dl>
                <p class="text-xs text-text-muted">
                    {{
                        $t(
                            'The theme is a device setting the browser keeps; the platform stores none.',
                        )
                    }}
                </p>
                <Button
                    v-if="canEdit"
                    type="button"
                    variant="outline"
                    class="w-fit"
                    data-test="edit-profile-fields"
                    @click="editing = true"
                >
                    {{ $t('Edit profile and settings') }}
                </Button>
            </template>
        </CardContent>
    </Card>
</template>
