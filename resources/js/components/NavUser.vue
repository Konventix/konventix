<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { ChevronsUpDown, Cookie, Keyboard } from '@lucide/vue';
import { computed } from 'vue';
import AdminInstanceVersion from '@/components/admin/AdminInstanceVersion.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuShortcut,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import UserInfo from '@/components/UserInfo.vue';
import UserMenuContent from '@/components/UserMenuContent.vue';
import { useAdminNavigation } from '@/composables/useAdminNavigation';
import { useCookieSettingsDialog } from '@/composables/useCookieSettingsDialog';
import { useShortcutHelp } from '@/composables/useShortcutHelp';

const page = usePage();
const user = computed(() => page.props.auth.user);
const { isMobile, state } = useSidebar();
const { admin } = useAdminNavigation();
const { open: openCookieSettings } = useCookieSettingsDialog();
const shortcutHelp = useShortcutHelp();

/** D-SRC-13: the keys are shown only while they work. */
const plainKeys = computed(() => admin.value?.shortcuts !== false);

/**
 * This renders only inside the console sidebar, which sits behind auth —
 * `user` is always present there. The type is nullable because the shared
 * prop is (a signed-out visitor on the brand shell), so this narrows for
 * the child components below rather than passing a `null` they can't take.
 */

/**
 * Inertia caches the rendered page tree per history entry; logging out has
 * to drop it, or the back button shows the previous user's page.
 */
function handleLogout(): void {
    router.flushAll();
}

/**
 * On a phone the sidebar's footer has no room for the cookie settings, the
 * shortcut help and the version, so they live in this menu (AdminSidebar
 * hides its own copies). The menu and the dialogs are all modal layers: a
 * dialog opened while the menu is still closing has its focus taken back by
 * the menu's trigger, so it waits for the menu to finish closing.
 */
let openOnceClosed: (() => void) | null = null;

function handleMenuClosed(event: Event): void {
    if (openOnceClosed === null) {
        return;
    }

    // The dialog takes the focus; the trigger must not take it back.
    event.preventDefault();
    openOnceClosed();
    openOnceClosed = null;
}

function openAfterMenu(open: () => void): void {
    openOnceClosed = open;
}
</script>

<template>
    <SidebarMenu v-if="user">
        <SidebarMenuItem>
            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <SidebarMenuButton
                        size="lg"
                        class="data-[state=open]:bg-sidebar-subtle data-[state=open]:text-sidebar-subtle-foreground"
                        data-test="sidebar-menu-button"
                    >
                        <UserInfo :user="user" />
                        <ChevronsUpDown class="ml-auto size-4" />
                    </SidebarMenuButton>
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    class="w-(--reka-dropdown-menu-trigger-width) min-w-56 rounded-lg"
                    :side="
                        isMobile
                            ? 'bottom'
                            : state === 'collapsed'
                              ? 'left'
                              : 'bottom'
                    "
                    align="end"
                    :side-offset="4"
                    @close-auto-focus="handleMenuClosed"
                >
                    <UserMenuContent :user="user" @logout="handleLogout">
                        <template v-if="isMobile" #extra>
                            <DropdownMenuItem
                                data-test="cookie-settings-item"
                                @select="openAfterMenu(openCookieSettings)"
                            >
                                <Cookie class="mr-2 h-4 w-4" />
                                {{ $t('Cookie settings') }}
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                data-test="shortcut-help-item"
                                @select="openAfterMenu(shortcutHelp.open)"
                            >
                                <Keyboard class="mr-2 h-4 w-4" />
                                {{ $t('Keyboard shortcuts') }}
                                <DropdownMenuShortcut
                                    v-if="plainKeys"
                                    aria-hidden="true"
                                    >?</DropdownMenuShortcut
                                >
                            </DropdownMenuItem>
                        </template>
                    </UserMenuContent>
                    <template v-if="isMobile && admin?.instance">
                        <DropdownMenuSeparator />
                        <DropdownMenuLabel class="p-0 font-normal">
                            <AdminInstanceVersion
                                :instance="admin.instance"
                                in-menu
                            />
                        </DropdownMenuLabel>
                    </template>
                </DropdownMenuContent>
            </DropdownMenu>
        </SidebarMenuItem>
    </SidebarMenu>
</template>
