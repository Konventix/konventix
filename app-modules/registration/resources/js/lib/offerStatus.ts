import { trans } from 'laravel-vue-i18n';
import { formatDateTime } from '@/lib/datetime';

export type OfferBadge = {
    text: string;
    variant: 'secondary' | 'outline';
};

/**
 * Why a registration type is missing on the event's public page, as a badge
 * for the event desk. A type on public sale (`offered`) needs no explanation,
 * so it gets none. Looked up per call, never at import time: the catalog
 * loads after the modules.
 */
export function offerBadge(
    offer: string,
    salesStart: string | null,
): OfferBadge | null {
    switch (offer) {
        case 'link':
            return { text: trans('Link only'), variant: 'secondary' };
        case 'invite':
            return { text: trans('Invitation only'), variant: 'secondary' };
        case 'ended':
            return { text: trans('Sale ended'), variant: 'secondary' };
        case 'not_yet':
            return salesStart === null
                ? null
                : {
                      text: trans('On sale from :date', {
                          date: formatDateTime(salesStart),
                      }),
                      variant: 'outline',
                  };
        default:
            return null;
    }
}
