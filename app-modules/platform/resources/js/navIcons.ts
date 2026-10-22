import {
    Activity,
    Building,
    FileText,
    HardDrive,
    HeartPulse,
    House,
    Image,
    LayoutDashboard,
    ListChecks,
    Menu,
    Palette,
    PanelBottom,
    Shield,
    ShieldAlert,
    Store,
    Type,
} from '@lucide/vue';
import type { Component } from 'vue';

/**
 * Icons this module's `NavigationItem`s name (`icon: '…'` in its provider).
 * `@/lib/navIcons` collects every module's file, so a new entry's icon is
 * added here and nowhere in the shell.
 */
export const navIcons: Record<string, Component> = {
    activity: Activity,
    building: Building,
    'file-text': FileText,
    'hard-drive': HardDrive,
    'heart-pulse': HeartPulse,
    house: House,
    image: Image,
    'layout-dashboard': LayoutDashboard,
    'list-checks': ListChecks,
    menu: Menu,
    palette: Palette,
    'panel-bottom': PanelBottom,
    shield: Shield,
    'shield-alert': ShieldAlert,
    store: Store,
    type: Type,
};
