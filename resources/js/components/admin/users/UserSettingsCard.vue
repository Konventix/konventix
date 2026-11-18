<script setup lang="ts">
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';

/**
 * #800: what the person set on their own profile and settings, read-only.
 * A null language or timezone means the account follows the brand's.
 */
const props = defineProps<{
    profile: Konventix.Identity.Data.UserProfileDetailData;
    settings: Konventix.Identity.Data.UserSettingsDetailData;
}>();
</script>

<template>
    <Card>
        <CardHeader>
            <CardTitle>{{ $t('Profile and settings') }}</CardTitle>
        </CardHeader>
        <CardContent class="flex flex-col gap-4 text-sm">
            <dl class="grid grid-cols-[minmax(0,10rem)_1fr] gap-x-4 gap-y-2">
                <dt class="text-text-muted">{{ $t('Tagline') }}</dt>
                <dd>{{ props.profile.tagline ?? '—' }}</dd>

                <dt class="text-text-muted">{{ $t('Status emoji') }}</dt>
                <dd>{{ props.profile.statusEmoji ?? '—' }}</dd>

                <dt class="text-text-muted">{{ $t('Social links') }}</dt>
                <dd>
                    <span v-if="props.profile.socialLinks.length === 0">—</span>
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
                        >{{ $t('Signed-in members of this brand') }}</template
                    >
                    <template v-else>{{
                        $t('Only people at the same event')
                    }}</template>
                </dd>

                <dt class="text-text-muted">
                    {{ $t('Listed in attendee lists') }}
                </dt>
                <dd>
                    {{ props.profile.listedInAttendees ? $t('Yes') : $t('No') }}
                </dd>

                <dt class="text-text-muted">{{ $t('Seat shown publicly') }}</dt>
                <dd>
                    {{ props.profile.showSeatPublicly ? $t('Yes') : $t('No') }}
                </dd>

                <dt class="text-text-muted">{{ $t('Language') }}</dt>
                <dd>
                    {{ props.settings.locale ?? $t('Follows the brand') }}
                </dd>

                <dt class="text-text-muted">{{ $t('Timezone') }}</dt>
                <dd>
                    {{ props.settings.timezone ?? $t('Follows the event') }}
                </dd>

                <dt class="text-text-muted">{{ $t('Email notifications') }}</dt>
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

                <dt class="text-text-muted">{{ $t('Console shortcuts') }}</dt>
                <dd>
                    {{ props.settings.consoleShortcuts ? $t('On') : $t('Off') }}
                </dd>
            </dl>
            <p class="text-xs text-text-muted">
                {{
                    $t(
                        'The theme is a device setting the browser keeps; the platform stores none.',
                    )
                }}
            </p>
        </CardContent>
    </Card>
</template>
