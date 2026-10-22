import { transChoice } from 'laravel-vue-i18n';

/**
 * A row ticket type's console figures (#611, D-REG-28): "1 row · 6 people ·
 * 10 seats" — the rows sold, the people they admit and the seats they hold.
 * The capacity bar beside it counts the seats; the people are the
 * attendance figure. Looked up when asked for, never at import time (the
 * catalog loads after the modules, `labels.ts`).
 */
type Figures = Konventix.Registration.Data.RowTicketFiguresData;

export function rowTicketFiguresText(figures: Figures): string {
    return [
        transChoice('{1} :count row|[0,*] :count rows', figures.rows),
        transChoice('{1} :count person|[0,*] :count people', figures.people),
        transChoice('{1} :count seat|[0,*] :count seats', figures.seats),
    ].join(' · ');
}
