import {
    BadgePercent,
    BookOpenCheck,
    Landmark,
    Layers,
    Package,
    Receipt,
    ShoppingBag,
    ShoppingCart,
    TicketPercent,
} from '@lucide/vue';
import type { Component } from 'vue';

/**
 * Icons this module's `NavigationItem`s name (`icon: '…'` in its provider).
 * `@/lib/navIcons` collects every module's file, so a new entry's icon is
 * added here and nowhere in the shell.
 */
export const navIcons: Record<string, Component> = {
    'badge-percent': BadgePercent,
    'book-open-check': BookOpenCheck,
    landmark: Landmark,
    layers: Layers,
    package: Package,
    receipt: Receipt,
    'shopping-bag': ShoppingBag,
    'shopping-cart': ShoppingCart,
    'ticket-percent': TicketPercent,
};
