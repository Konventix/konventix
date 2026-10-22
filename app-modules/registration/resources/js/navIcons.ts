import { BadgePercent, ClipboardList, Gauge, Ticket } from '@lucide/vue';
import type { Component } from 'vue';

/**
 * Icons this module's `NavigationItem`s name (`icon: '…'` in its provider).
 * `@/lib/navIcons` collects every module's file, so a new entry's icon is
 * added here and nowhere in the shell.
 */
export const navIcons: Record<string, Component> = {
    'badge-percent': BadgePercent,
    'clipboard-list': ClipboardList,
    gauge: Gauge,
    ticket: Ticket,
};
