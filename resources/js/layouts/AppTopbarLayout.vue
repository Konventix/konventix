<script setup lang="ts">
import AppFooter from '@/components/AppFooter.vue';
import AppTopbar from '@/components/AppTopbar.vue';
import ConfirmHost from '@/components/ConfirmHost.vue';
import EmailVerificationBanner from '@/components/EmailVerificationBanner.vue';
import EnvironmentRibbon from '@/components/EnvironmentRibbon.vue';
import RouteAnnouncer from '@/components/RouteAnnouncer.vue';
import SkipToContent from '@/components/SkipToContent.vue';
import { Toaster } from '@/components/ui/sonner';
import { resolveRegisteredComponent } from '@/lib/moduleComponents';
import { FEEDBACK_CLEARANCE_CLASS, toasterOffsets } from '@/lib/toasterOffset';

// Support's floating report button (ADR-0063, #88), contributed by the
// module and resolved by name — the shell learns nothing about it and
// renders nothing when it is absent, the same skip AdminLayout already
// uses for the cookie dialog.
const supportLauncher = resolveRegisteredComponent('support/SupportLauncher');

// Messaging's offer to turn on push on this device (#433), resolved by name
// like the launcher: the shell renders nothing when the module is absent.
const pushPromptBanner = resolveRegisteredComponent(
    'messaging/PushPromptBanner',
);

// Compliance's post-login "a required text changed" notice (#380).
const consentNotice = resolveRegisteredComponent('compliance/ConsentNotice');

/**
 * The brand-facing shell: one topbar for visitors and members alike, the
 * page, then the operator's footer. There is no brand sidebar — a brand host
 * has a topbar, the operator console has a sidebar (ADR-0029), and neither
 * has both.
 *
 * `main` carries the skip link's target: `tabindex="-1"` keeps the landmark
 * out of the tab order while letting the fragment link move focus into it,
 * without which the skip scrolls but leaves focus in the navigation
 * (WCAG 2.4.1).
 */
</script>

<template>
    <div class="flex min-h-screen flex-col bg-background">
        <SkipToContent />
        <RouteAnnouncer />
        <EnvironmentRibbon />
        <EmailVerificationBanner />
        <component :is="consentNotice" v-if="consentNotice" />
        <component :is="pushPromptBanner" v-if="pushPromptBanner" />
        <AppTopbar />
        <!--
            No container of its own: pages own their width and padding here
            the same way they did inside the sidebar inset, and a full-bleed
            hero must be able to reach the edges.
        -->
        <main id="main-content" tabindex="-1" class="flex-1">
            <slot />
        </main>
        <!-- Room at the end for the feedback button, which floats over it (#761). -->
        <AppFooter :class="supportLauncher ? FEEDBACK_CLEARANCE_CLASS : ''" />
        <!-- Clears the feedback button while it is mounted (#319). -->
        <Toaster v-bind="toasterOffsets(supportLauncher !== null)" />
        <ConfirmHost />
        <component :is="supportLauncher" v-if="supportLauncher" />
    </div>
</template>
