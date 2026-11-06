<script setup lang="ts">
import { Form, Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref, useTemplateRef } from 'vue';
import MembershipImageController from '@/actions/Konventix/Identity/Http/Controllers/MembershipImageController';
import ProfileController from '@/actions/Konventix/Identity/Http/Controllers/ProfileController';
import DeleteUser from '@/components/DeleteUser.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import ProfileDisclosureFields from '@/components/ProfileDisclosureFields.vue';
import StatusEmojiField from '@/components/StatusEmojiField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { focusFirstInvalid, useFormField } from '@/composables/useFormField';
import { browserTimezone } from '@/lib/datetime';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { edit } from '@/routes/profile';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Profile settings',
                href: edit(),
            },
        ],
    },
});

const { profile, membershipImages, steamAvatarUrl, slots, consoleShortcuts } =
    defineProps<{
        profile: {
            name: string;
            email: string;
            username: string;
            tagline: string | null;
            statusEmoji: string | null;
            socialLinks: Record<string, string>;
            visibility: 'public' | 'internal' | 'event';
            /** ADR-0064: opt-in to be named on event attendee lists. */
            listedInAttendees: boolean;
            /** ADR-0089: opt-in to be named on an event's public seat plan. */
            showSeatPublicly: boolean;
            timezone: string | null;
            /** ADR-0068 §4: null follows the site's language. */
            locale: string | null;
        };
        membershipImages: {
            avatarUrl: string | null;
            bannerUrl: string | null;
        };
        steamAvatarUrl: string | null;
        /**
         * D-SRC-13/14: the switch for the console's plain-key shortcuts. Null on a
         * brand host: only the profile settings reached from the operator console
         * offer it.
         */
        consoleShortcuts: { enabled: boolean } | null;
        /** UI-slot contributions (`settings.profile`): modules add to this page. */
        slots: {
            module: string;
            component: string;
            props: Record<string, unknown>;
        }[];
    }>();

/**
 * Every IANA zone the browser's own database knows (#243). Read from `Intl`
 * rather than shipped as a list: a hard-coded one goes stale the next time a
 * country moves its clocks, and the server validates against PHP's database
 * anyway. Older engines without `supportedValuesOf` still get their own zone
 * and UTC, which is enough to keep the form submittable.
 *
 * Server-side there is no list at all, only the stored value: node's ICU and
 * the browser's do not ship the same zone table, and rendering one on the
 * server and the other on hydration is a guaranteed mismatch on this page.
 * The browser's first render has to be that same short list, so the full one
 * waits for `onMounted` rather than for `window` (#653, SSR).
 */
const mounted = ref(false);

onMounted(() => {
    mounted.value = true;
});

const timezones = computed<string[]>(() => {
    if (!mounted.value) {
        return profile.timezone === null ? [] : [profile.timezone];
    }

    const supported =
        typeof Intl.supportedValuesOf === 'function'
            ? Intl.supportedValuesOf('timeZone')
            : ['UTC'];

    // The stored value and the browser's own are always offerable, even when
    // the browser has never heard of one of them.
    return [
        ...new Set(
            [...supported, browserTimezone(), profile.timezone].filter(
                (zone): zone is string => zone !== null,
            ),
        ),
    ].sort();
});

// The empty string is the "no zone of my own" choice, which the server stores
// as null (#243). It is the default an account starts with, not a missing
// value: every timestamp is then read on this device's clock.
const timezone = ref(profile.timezone ?? '');

// Named separately so the template reads it once rather than calling into
// `Intl` on every re-render.
// Unknown on the server, which has no browser: an ellipsis until mounted.
const browserZone = computed(() => (mounted.value ? browserTimezone() : '…'));

/**
 * Every field of the profile form tied to its error through `useFormField`
 * (#180). The ones with a line of help under them name it as a hint, so the
 * control is described by the hint first and the refusal after it.
 */
const fields = {
    name: useFormField('name'),
    email: useFormField('email'),
    username: useFormField('username', { hint: true }),
    tagline: useFormField('tagline'),
    statusEmoji: useFormField('statusEmoji', { hint: true }),
    visibility: useFormField('visibility'),
    timezone: useFormField('timezone', { hint: true }),
    locale: useFormField('locale', { hint: true }),
};

/** `socialLinks.steam` → id `socialLinks-steam`, and so on. */
const socialFields = {
    steam: useFormField('socialLinks.steam', { hint: true }),
    discord: useFormField('socialLinks.discord', { hint: true }),
    twitch: useFormField('socialLinks.twitch', { hint: true }),
    youtube: useFormField('socialLinks.youtube', { hint: true }),
    x: useFormField('socialLinks.x', { hint: true }),
    instagram: useFormField('socialLinks.instagram', { hint: true }),
    website: useFormField('socialLinks.website', { hint: true }),
};

/**
 * The uploads post on their own (`useForm`), not through the profile form.
 * The Steam copy's refusal is about a button, so the button is described by
 * it and nothing is marked invalid (`aria-invalid` is not a button state).
 */
const imageFields = {
    avatar: useFormField('avatar'),
    banner: useFormField('banner'),
    steam: useFormField('steam', { scope: 'avatar' }),
};

// Each block owns its refusals; focus must not jump to another block's stale
// invalid field (#369).
const profileForm = useTemplateRef('profileForm');
const avatarBlock = useTemplateRef<HTMLElement>('avatarBlock');
const bannerBlock = useTemplateRef<HTMLElement>('bannerBlock');

const avatarForm = useForm<{ file: File | null }>({ file: null });
const bannerForm = useForm<{ file: File | null }>({ file: null });
const page = usePage();

// The empty string is "Default": no language of my own, speak whatever this
// site speaks — stored as null (ADR-0068 §4). The option names that language
// in itself, so a reader who cannot read the current one still finds theirs.
const locale = ref(profile.locale ?? '');
const siteLanguage = computed(
    () =>
        page.props.locales.find(
            (option) => option.code === page.props.contentLocale,
        )?.name ?? page.props.contentLocale,
);

function submitAvatar(event: Event): void {
    const input = event.target as HTMLInputElement;
    avatarForm.file = input.files?.[0] ?? null;

    if (avatarForm.file === null) {
        return;
    }

    avatarForm.post(MembershipImageController.storeAvatar().url, {
        forceFormData: true,
        preserveScroll: true,
        onError: () => focusFirstInvalid(avatarBlock.value),
        onFinish: () => {
            avatarForm.reset('file');
            input.value = '';
        },
    });
}

function copySteamAvatar(): void {
    router.post(
        MembershipImageController.copySteam().url,
        {},
        { preserveScroll: true },
    );
}

function submitBanner(event: Event): void {
    const input = event.target as HTMLInputElement;
    bannerForm.file = input.files?.[0] ?? null;

    if (bannerForm.file === null) {
        return;
    }

    bannerForm.post(MembershipImageController.storeBanner().url, {
        forceFormData: true,
        preserveScroll: true,
        onError: () => focusFirstInvalid(bannerBlock.value),
        onFinish: () => {
            bannerForm.reset('file');
            input.value = '';
        },
    });
}
</script>

<template>
    <Head :title="$t('Profile settings')" />

    <h1 class="sr-only">{{ $t('Profile settings') }}</h1>

    <div class="flex flex-col space-y-6">
        <Heading
            variant="small"
            :title="$t('Profile')"
            :description="$t('Update your name and email address')"
        />

        <template v-for="slot in slots" :key="slot.component">
            <component
                :is="resolveRegisteredComponent(slot.component)"
                v-bind="slot.props"
            />
        </template>

        <Form
            v-bind="ProfileController.update.form()"
            class="space-y-6"
            v-slot="{ errors, processing }"
            novalidate
            ref="profileForm"
            @error="focusFirstInvalid(profileForm?.$el ?? null)"
        >
            <div class="grid gap-2">
                <Label :for="fields.name.id">{{ $t('Name') }}</Label>
                <Input
                    v-bind="fields.name.inputAttrs(errors.name)"
                    class="mt-1 block w-full"
                    name="name"
                    :default-value="profile.name"
                    required
                    autocomplete="name"
                    :placeholder="$t('Full name')"
                />
                <InputError
                    :id="fields.name.errorId"
                    class="mt-2"
                    :message="errors.name"
                />
            </div>

            <div class="grid gap-2">
                <Label :for="fields.email.id">{{ $t('Email address') }}</Label>
                <Input
                    v-bind="fields.email.inputAttrs(errors.email)"
                    type="email"
                    class="mt-1 block w-full"
                    name="email"
                    :default-value="profile.email"
                    required
                    autocomplete="username"
                    :placeholder="$t('Email address')"
                />
                <InputError
                    :id="fields.email.errorId"
                    class="mt-2"
                    :message="errors.email"
                />
            </div>

            <div class="grid gap-2">
                <Label :for="fields.username.id">{{ $t('Username') }}</Label>
                <Input
                    v-bind="fields.username.inputAttrs(errors.username)"
                    class="mt-1 block w-full"
                    name="username"
                    :default-value="profile.username"
                    required
                    autocomplete="off"
                    :placeholder="'ada-lovelace'"
                />
                <p :id="fields.username.hintId" class="text-sm text-text-muted">
                    {{
                        $t(
                            'Letters, numbers, hyphens, underscores and dots — starts and ends with a letter or number.',
                        )
                    }}
                </p>
                <InputError
                    :id="fields.username.errorId"
                    class="mt-2"
                    :message="errors.username"
                />
            </div>

            <div class="grid gap-2">
                <Label :for="fields.tagline.id">{{ $t('Tagline') }}</Label>
                <Input
                    v-bind="fields.tagline.inputAttrs(errors.tagline)"
                    class="mt-1 block w-full"
                    name="tagline"
                    :default-value="profile.tagline ?? ''"
                    maxlength="140"
                    :placeholder="$t('A short line about you')"
                />
                <InputError
                    :id="fields.tagline.errorId"
                    class="mt-2"
                    :message="errors.tagline"
                />
            </div>

            <div class="grid gap-2">
                <Label :for="fields.statusEmoji.id">{{
                    $t('Status emoji')
                }}</Label>
                <StatusEmojiField
                    v-bind="fields.statusEmoji.inputAttrs(errors.statusEmoji)"
                    name="statusEmoji"
                    :default-value="profile.statusEmoji ?? ''"
                />
                <p
                    :id="fields.statusEmoji.hintId"
                    class="text-sm text-text-muted"
                >
                    {{ $t('A single emoji.') }}
                </p>
                <InputError
                    :id="fields.statusEmoji.errorId"
                    class="mt-2"
                    :message="errors.statusEmoji"
                />
            </div>

            <fieldset class="grid gap-2">
                <legend class="text-sm leading-none font-medium">
                    {{ $t('Who can see your profile page') }}
                </legend>
                <label class="flex items-start gap-2 text-sm">
                    <input
                        type="radio"
                        name="visibility"
                        value="public"
                        class="mt-1 size-4 accent-accent"
                        :checked="profile.visibility === 'public'"
                        v-bind="
                            fields.visibility.memberAttrs(errors.visibility)
                        "
                    />
                    <span>
                        <span class="block">{{ $t('Public') }}</span>
                        <span class="block text-text-muted">{{
                            $t('Anyone, even without an account')
                        }}</span>
                    </span>
                </label>
                <label class="flex items-start gap-2 text-sm">
                    <input
                        type="radio"
                        name="visibility"
                        value="internal"
                        class="mt-1 size-4 accent-accent"
                        :checked="profile.visibility === 'internal'"
                        v-bind="
                            fields.visibility.memberAttrs(errors.visibility)
                        "
                    />
                    <span>
                        <span class="block">{{ $t('Internal') }}</span>
                        <span class="block text-text-muted">{{
                            $t('Signed-in members of this brand')
                        }}</span>
                    </span>
                </label>
                <label class="flex items-start gap-2 text-sm">
                    <input
                        type="radio"
                        name="visibility"
                        value="event"
                        class="mt-1 size-4 accent-accent"
                        :checked="profile.visibility === 'event'"
                        v-bind="
                            fields.visibility.memberAttrs(errors.visibility)
                        "
                    />
                    <span>
                        <span class="block">{{ $t('Event only') }}</span>
                        <span class="block text-text-muted">{{
                            $t('People confirmed for the same event')
                        }}</span>
                    </span>
                </label>
                <InputError
                    :id="fields.visibility.errorId"
                    class="mt-2"
                    :message="errors.visibility"
                />
            </fieldset>

            <!-- ADR-0064 §1 and ADR-0089 §1: two separate choices, neither
                 implied by a public profile. -->
            <ProfileDisclosureFields
                :listed-in-attendees="profile.listedInAttendees"
                :show-seat-publicly="profile.showSeatPublicly"
                :errors="errors"
            />

            <div class="grid grid-cols-[minmax(0,1fr)] gap-2">
                <Label :for="fields.timezone.id">{{ $t('Timezone') }}</Label>
                <NativeSelect
                    v-bind="fields.timezone.inputAttrs(errors.timezone)"
                    v-model="timezone"
                    name="timezone"
                >
                    <option value="">
                        {{ $t('Browser (:zone)', { zone: browserZone }) }}
                    </option>
                    <option v-for="zone in timezones" :key="zone" :value="zone">
                        {{ zone }}
                    </option>
                </NativeSelect>
                <p :id="fields.timezone.hintId" class="text-sm text-text-muted">
                    {{
                        $t(
                            'Every date and time on this site is shown in this zone. Leave it on “Browser” to follow whichever device you are reading on.',
                        )
                    }}
                </p>
                <InputError
                    :id="fields.timezone.errorId"
                    class="mt-2"
                    :message="errors.timezone"
                />
            </div>

            <div class="grid grid-cols-[minmax(0,1fr)] gap-2">
                <Label :for="fields.locale.id">{{ $t('Language') }}</Label>
                <NativeSelect
                    v-bind="fields.locale.inputAttrs(errors.locale)"
                    v-model="locale"
                    name="locale"
                >
                    <option value="">
                        {{ $t('Default (:name)', { name: siteLanguage }) }}
                    </option>
                    <option
                        v-for="option in page.props.locales"
                        :key="option.code"
                        :value="option.code"
                    >
                        {{ option.name }}
                    </option>
                </NativeSelect>
                <p :id="fields.locale.hintId" class="text-sm text-text-muted">
                    {{
                        $t('Leave it on Default to follow the site’s language.')
                    }}
                </p>
                <InputError
                    :id="fields.locale.errorId"
                    class="mt-2"
                    :message="errors.locale"
                />
            </div>

            <div class="grid gap-4">
                <p class="text-sm leading-none font-medium">
                    {{ $t('Social links') }}
                </p>

                <div class="grid gap-2">
                    <Label :for="socialFields.steam.id">{{ 'Steam' }}</Label>
                    <Input
                        v-bind="
                            socialFields.steam.inputAttrs(
                                errors['socialLinks.steam'],
                            )
                        "
                        class="mt-1 block w-full"
                        name="socialLinks[steam]"
                        :default-value="profile.socialLinks.steam ?? ''"
                        :placeholder="$t('Steam handle')"
                    />
                    <p
                        :id="socialFields.steam.hintId"
                        class="text-sm text-text-muted"
                    >
                        {{
                            $t(
                                'Your custom URL name, not the full link: 2-32 letters, digits, - or _.',
                            )
                        }}
                    </p>
                    <InputError
                        :id="socialFields.steam.errorId"
                        class="mt-2"
                        :message="errors['socialLinks.steam']"
                    />
                </div>

                <div class="grid gap-2">
                    <Label :for="socialFields.discord.id">{{
                        'Discord'
                    }}</Label>
                    <Input
                        v-bind="
                            socialFields.discord.inputAttrs(
                                errors['socialLinks.discord'],
                            )
                        "
                        class="mt-1 block w-full"
                        name="socialLinks[discord]"
                        :default-value="profile.socialLinks.discord ?? ''"
                        :placeholder="$t('Discord username')"
                    />
                    <p
                        :id="socialFields.discord.hintId"
                        class="text-sm text-text-muted"
                    >
                        {{
                            $t(
                                'Username only: 2-32 lowercase letters, digits, . or _.',
                            )
                        }}
                    </p>
                    <InputError
                        :id="socialFields.discord.errorId"
                        class="mt-2"
                        :message="errors['socialLinks.discord']"
                    />
                </div>

                <div class="grid gap-2">
                    <Label :for="socialFields.twitch.id">{{ 'Twitch' }}</Label>
                    <Input
                        v-bind="
                            socialFields.twitch.inputAttrs(
                                errors['socialLinks.twitch'],
                            )
                        "
                        class="mt-1 block w-full"
                        name="socialLinks[twitch]"
                        :default-value="profile.socialLinks.twitch ?? ''"
                        :placeholder="$t('Twitch channel')"
                    />
                    <p
                        :id="socialFields.twitch.hintId"
                        class="text-sm text-text-muted"
                    >
                        {{ $t('Channel name: 3-25 letters, digits or _.') }}
                    </p>
                    <InputError
                        :id="socialFields.twitch.errorId"
                        class="mt-2"
                        :message="errors['socialLinks.twitch']"
                    />
                </div>

                <div class="grid gap-2">
                    <Label :for="socialFields.youtube.id">{{
                        'YouTube'
                    }}</Label>
                    <Input
                        v-bind="
                            socialFields.youtube.inputAttrs(
                                errors['socialLinks.youtube'],
                            )
                        "
                        class="mt-1 block w-full"
                        name="socialLinks[youtube]"
                        :default-value="profile.socialLinks.youtube ?? ''"
                        :placeholder="'@channel'"
                    />
                    <p
                        :id="socialFields.youtube.hintId"
                        class="text-sm text-text-muted"
                    >
                        {{
                            $t(
                                'Handle: 3-30 letters, digits, . _ or -; the @ is optional.',
                            )
                        }}
                    </p>
                    <InputError
                        :id="socialFields.youtube.errorId"
                        class="mt-2"
                        :message="errors['socialLinks.youtube']"
                    />
                </div>

                <div class="grid gap-2">
                    <Label :for="socialFields.x.id">{{ 'X' }}</Label>
                    <Input
                        v-bind="
                            socialFields.x.inputAttrs(errors['socialLinks.x'])
                        "
                        class="mt-1 block w-full"
                        name="socialLinks[x]"
                        :default-value="profile.socialLinks.x ?? ''"
                        :placeholder="$t('Handle')"
                    />
                    <p
                        :id="socialFields.x.hintId"
                        class="text-sm text-text-muted"
                    >
                        {{
                            $t(
                                'Handle without the @: 1-15 letters, digits or _.',
                            )
                        }}
                    </p>
                    <InputError
                        :id="socialFields.x.errorId"
                        class="mt-2"
                        :message="errors['socialLinks.x']"
                    />
                </div>

                <div class="grid gap-2">
                    <Label :for="socialFields.instagram.id">{{
                        'Instagram'
                    }}</Label>
                    <Input
                        v-bind="
                            socialFields.instagram.inputAttrs(
                                errors['socialLinks.instagram'],
                            )
                        "
                        class="mt-1 block w-full"
                        name="socialLinks[instagram]"
                        :default-value="profile.socialLinks.instagram ?? ''"
                        :placeholder="$t('Instagram handle')"
                    />
                    <p
                        :id="socialFields.instagram.hintId"
                        class="text-sm text-text-muted"
                    >
                        {{ $t('Username: 1-30 letters, digits, . or _.') }}
                    </p>
                    <InputError
                        :id="socialFields.instagram.errorId"
                        class="mt-2"
                        :message="errors['socialLinks.instagram']"
                    />
                </div>

                <div class="grid gap-2">
                    <Label :for="socialFields.website.id">{{
                        $t('Website')
                    }}</Label>
                    <Input
                        v-bind="
                            socialFields.website.inputAttrs(
                                errors['socialLinks.website'],
                            )
                        "
                        type="url"
                        class="mt-1 block w-full"
                        name="socialLinks[website]"
                        :default-value="profile.socialLinks.website ?? ''"
                        :placeholder="'https://example.com'"
                    />
                    <p
                        :id="socialFields.website.hintId"
                        class="text-sm text-text-muted"
                    >
                        {{ $t('Full address including https://.') }}
                    </p>
                    <InputError
                        :id="socialFields.website.errorId"
                        class="mt-2"
                        :message="errors['socialLinks.website']"
                    />
                </div>
            </div>

            <div class="flex items-center gap-4">
                <Button
                    :disabled="processing"
                    data-test="update-profile-button"
                    >{{ $t('Save') }}</Button
                >
            </div>
        </Form>
    </div>

    <div class="flex flex-col space-y-6">
        <Heading
            variant="small"
            :title="$t('Profile images')"
            :description="
                $t(
                    'Your avatar and banner as this brand\'s community sees them',
                )
            "
        />

        <div class="grid gap-6">
            <div ref="avatarBlock" class="grid gap-2">
                <Label :for="imageFields.avatar.id">{{ $t('Avatar') }}</Label>
                <div class="flex items-center gap-4">
                    <div
                        class="h-16 w-16 shrink-0 overflow-hidden rounded-full edge-surfaces border-border bg-surface-muted"
                        aria-hidden="true"
                    >
                        <img
                            v-if="membershipImages.avatarUrl"
                            :src="membershipImages.avatarUrl"
                            alt=""
                            class="h-full w-full object-cover"
                        />
                    </div>
                    <div class="flex min-w-0 flex-1 flex-col gap-2">
                        <Input
                            v-bind="
                                imageFields.avatar.inputAttrs(
                                    avatarForm.errors.file,
                                )
                            "
                            type="file"
                            class="max-w-sm"
                            accept="image/png,image/jpeg,image/gif,image/webp"
                            data-test="avatar-input"
                            @change="submitAvatar"
                        />
                        <InputError
                            :id="imageFields.avatar.errorId"
                            :message="avatarForm.errors.file"
                        />
                        <Button
                            v-if="steamAvatarUrl"
                            type="button"
                            variant="secondary"
                            size="sm"
                            data-test="use-steam-avatar-button"
                            :aria-describedby="
                                imageFields.steam.describedBy(
                                    (page.props.errors as any)?.steam,
                                )
                            "
                            @click="copySteamAvatar"
                        >
                            {{ $t('Use my Steam avatar') }}
                        </Button>
                        <InputError
                            :id="imageFields.steam.errorId"
                            :message="(page.props.errors as any)?.steam"
                        />
                        <Form
                            v-if="membershipImages.avatarUrl"
                            v-bind="
                                MembershipImageController.destroyAvatar.form()
                            "
                            v-slot="{ processing: removingAvatar }"
                        >
                            <Button
                                type="submit"
                                variant="secondary"
                                size="sm"
                                :disabled="removingAvatar"
                                data-test="remove-avatar-button"
                            >
                                {{ $t('Remove avatar') }}
                            </Button>
                        </Form>
                    </div>
                </div>
            </div>

            <div ref="bannerBlock" class="grid gap-2">
                <Label :for="imageFields.banner.id">{{ $t('Banner') }}</Label>
                <div class="flex flex-col gap-2">
                    <div
                        class="h-24 w-full max-w-md overflow-hidden rounded-surfaces-panel edge-surfaces border-border bg-surface-muted"
                        aria-hidden="true"
                    >
                        <img
                            v-if="membershipImages.bannerUrl"
                            :src="membershipImages.bannerUrl"
                            alt=""
                            class="h-full w-full object-cover"
                        />
                    </div>
                    <Input
                        v-bind="
                            imageFields.banner.inputAttrs(
                                bannerForm.errors.file,
                            )
                        "
                        type="file"
                        class="max-w-sm"
                        accept="image/png,image/jpeg,image/gif,image/webp"
                        data-test="banner-input"
                        @change="submitBanner"
                    />
                    <InputError
                        :id="imageFields.banner.errorId"
                        :message="bannerForm.errors.file"
                    />
                    <Form
                        v-if="membershipImages.bannerUrl"
                        v-bind="MembershipImageController.destroyBanner.form()"
                        v-slot="{ processing: removingBanner }"
                    >
                        <Button
                            type="submit"
                            variant="secondary"
                            size="sm"
                            class="w-fit"
                            :disabled="removingBanner"
                            data-test="remove-banner-button"
                        >
                            {{ $t('Remove banner') }}
                        </Button>
                    </Form>
                </div>
            </div>
        </div>
    </div>

    <div
        v-if="consoleShortcuts"
        class="flex flex-col space-y-6"
        data-test="console-shortcuts"
    >
        <Heading
            variant="small"
            :title="$t('Keyboard shortcuts')"
            :description="
                $t(
                    'Single keys such as ? / s and g then a letter, in the admin console. Ctrl/Cmd+K always works.',
                )
            "
        />
        <Form
            v-bind="ProfileController.updateShortcuts.form()"
            class="space-y-4"
            v-slot="{ processing }"
        >
            <input type="hidden" name="enabled" value="0" />
            <label class="flex items-start gap-2 text-sm">
                <input
                    type="checkbox"
                    name="enabled"
                    value="1"
                    class="mt-1 size-4 accent-accent"
                    data-test="console-shortcuts-toggle"
                    :checked="consoleShortcuts.enabled"
                />
                <span>{{
                    $t('Use single-key shortcuts in the admin console')
                }}</span>
            </label>
            <Button
                :disabled="processing"
                data-test="update-console-shortcuts-button"
                >{{ $t('Save') }}</Button
            >
        </Form>
    </div>

    <DeleteUser />
</template>
