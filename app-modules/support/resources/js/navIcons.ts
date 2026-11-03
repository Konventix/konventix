import { LifeBuoy } from '@lucide/vue';
import type { Component } from 'vue';

/**
 * Icons this module's `NavigationItem`s name (`icon: '…'` in its provider).
 * `@/lib/navIcons` collects every module's file, so a new entry's icon is
 * added here and nowhere in the shell. The escalation's `bell-ring` left with
 * its page (#649 AP4): the chains page is Messaging's.
 */
export const navIcons: Record<string, Component> = {
    'life-buoy': LifeBuoy,
};
