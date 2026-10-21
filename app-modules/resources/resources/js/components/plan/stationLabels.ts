import {
    Coffee,
    Info,
    MapPin,
    PackageCheck,
    Trophy,
    UserCheck,
} from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import type { Component } from 'vue';
import type { HeadingDirection } from './stations';
import { headingDirection } from './stations';

/**
 * The words and icons for stations (ADR-0086), kept beside `stations.ts`
 * rather than in `labels.ts`: catalog lookups happen when asked for, never at
 * import time (ADR-0068), and an unknown wire value falls through unchanged
 * so a type added on the server before the client knows it still renders.
 *
 * Every type has an icon, because the type is never told by colour alone
 * (BFSG); an unknown type gets the generic pin.
 */
const ICONS: Record<string, Component> = {
    checkin: UserCheck,
    infopoint: Info,
    tournament_desk: Trophy,
    coffee_bar: Coffee,
    pickup: PackageCheck,
};

export function stationIcon(type: string | null): Component {
    return (type !== null && ICONS[type]) || MapPin;
}

export function stationTypeLabel(type: string): string {
    const labels: Record<string, string> = {
        checkin: trans('Check-in'),
        infopoint: trans('Infopoint'),
        tournament_desk: trans('Tournament desk'),
        coffee_bar: trans('Coffee bar'),
        pickup: trans('Pickup point'),
    };

    return labels[type] ?? type;
}

/** "Heading: up and right" — the plan's top edge is "up", whatever the viewer's orientation. */
export function headingDirectionLabel(direction: HeadingDirection): string {
    const labels: Record<HeadingDirection, string> = {
        up: trans('Heading: up'),
        'up-right': trans('Heading: up and right'),
        right: trans('Heading: right'),
        'down-right': trans('Heading: down and right'),
        down: trans('Heading: down'),
        'down-left': trans('Heading: down and left'),
        left: trans('Heading: left'),
        'up-left': trans('Heading: up and left'),
    };

    return labels[direction];
}

/**
 * The hover tooltip of a station: "Welcome desk (Check-in) · Heading: up",
 * with "· Inactive" when it is switched off.
 */
export function stationTitle(
    name: string,
    type: string | null,
    heading: number,
    active: boolean,
): string {
    const parts = [
        type === null ? name : `${name} (${stationTypeLabel(type)})`,
        headingDirectionLabel(headingDirection(heading)),
    ];

    if (!active) {
        parts.push(trans('Inactive'));
    }

    return parts.join(' · ');
}
