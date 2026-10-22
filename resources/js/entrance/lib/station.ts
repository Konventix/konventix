import { t } from './i18n';

/**
 * Where on the event's plan the checkpoint stands (D-ADM-09, #620): the
 * station the delta names in `checkpoint.station`. Null when the checkpoint
 * has none, or when its station has left the plan (withdrawn, switched off or
 * removed) — the device then shows nothing. A server older than 0.35.0 does
 * not send the key at all, which reads the same.
 */
export type DeviceStation = { name: string; type: string };

/**
 * The word for a station type, or null for one this client does not know (a
 * type a later server adds): the line then names the station only. The keys
 * are literal because the translation check reads them from the source.
 */
export function stationTypeLabel(type: string): string | null {
    switch (type) {
        case 'checkin':
            return t('Check-in');
        case 'infopoint':
            return t('Infopoint');
        case 'tournament_desk':
            return t('Tournament desk');
        case 'coffee_bar':
            return t('Coffee bar');
        case 'pickup':
            return t('Pickup point');
        default:
            return null;
    }
}

/** "Station: Einlass Nord (Check-in)" for the header, or null when there is none to show. */
export function stationLine(
    station: DeviceStation | null | undefined,
): string | null {
    const name = station?.name.trim() ?? '';

    if (station == null || name === '') {
        return null;
    }

    const type = stationTypeLabel(station.type);

    return type === null
        ? t('Station: :name', { name })
        : t('Station: :name (:type)', { name, type });
}
