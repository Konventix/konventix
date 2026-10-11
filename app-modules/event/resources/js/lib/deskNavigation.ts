import type { Component } from 'vue';

export type DeskLink = {
    key: string;
    label: string;
    href: string;
    icon: Component;
};

type RouteHelper = (id: string) => { url: string };

export type DeskLinksInput = {
    eventId: string;
    /** Which gateable modules the event's brand has switched on. */
    modules: Record<string, boolean>;
    /** Capabilities that open a link; a link never leads to a 403. */
    can: {
        attendees: boolean;
        entrance: boolean;
        pos: boolean;
        sponsors: boolean;
    };
    routes: Record<string, RouteHelper>;
    labels: Record<string, string>;
    icons: Record<string, Component>;
};

/**
 * The areas the event desk links out to, in desk order. Visibility lives
 * here (not in the template) so the wide-screen row and the phone menu
 * cannot drift apart.
 */
export function deskLinks(input: DeskLinksInput): DeskLink[] {
    const { modules, can } = input;
    const visible: [string, boolean][] = [
        ['edit', true],
        ['hub', true],
        ['agenda', !!modules.agenda],
        ['staffing', !!modules.staffing],
        ['sponsors', !!modules.sponsoring && can.sponsors],
        ['shoutbox', !!modules.community],
        ['attendees', can.attendees],
        ['entrance', can.entrance],
        ['pos', can.pos],
    ];

    return visible
        .filter(([, show]) => show)
        .map(([key]) => ({
            key,
            label: input.labels[key] ?? key,
            href: input.routes[key](input.eventId).url,
            icon: input.icons[key],
        }));
}
