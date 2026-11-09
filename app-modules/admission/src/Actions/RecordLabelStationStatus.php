<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Konventix\Admission\Enums\PrinterState;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Stores what a station's client reports about itself and its printer
 * (label-station#3): version, printer state, labels left on the roll when the
 * client knows, and a short detail. Only the latest report is kept, on the
 * station row; there is no history. Written quietly, so a report is not an edit
 * of the station. Run as the label-station system actor, scoped by the
 * station the token resolved.
 */
final class RecordLabelStationStatus implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    /**
     * @param  list<string>|null  $prints  what the client can print; null leaves what the station had (#759)
     */
    public function handle(LabelStation $station, string $clientVersion, PrinterState $printerState, ?int $labelsRemaining, ?string $detail, ?array $prints = null): void
    {
        $detail = $detail === null ? null : trim($detail);

        $station->forceFill([
            'client_version' => $clientVersion,
            'printer_state' => $printerState,
            'labels_remaining' => $labelsRemaining,
            'status_detail' => $detail === '' ? null : $detail,
            'status_reported_at' => now(),
            ...($prints === null ? [] : ['prints' => $prints]),
        ])->saveQuietly();
    }
}
