import {
    LayoutTemplate,
    Mail,
    MailX,
    PhoneCall,
    Send,
    Workflow,
} from '@lucide/vue';
import type { Component } from 'vue';

/**
 * Icons this module's `NavigationItem`s name (`icon: '…'` in its provider).
 * `@/lib/navIcons` collects every module's file, so a new entry's icon is
 * added here and nowhere in the shell.
 */
export const navIcons: Record<string, Component> = {
    'layout-template': LayoutTemplate,
    mail: Mail,
    'mail-x': MailX,
    'phone-call': PhoneCall,
    send: Send,
    workflow: Workflow,
};
