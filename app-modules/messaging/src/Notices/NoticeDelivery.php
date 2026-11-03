<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * How an operator wants one notice type delivered (D-NTF-05). A type
 * declares its default (`NoticeType::$defaultDelivery`); the operator's
 * choice on the chains page overrides it per type.
 *
 * - `Chain`: stage 1 at once or after its own delay, further stages while
 *   nobody reacts (D-NTF-01, Support's D-ESC-03..10).
 * - `DailySummary`: the notice is recorded and reported once, at 08:00 in
 *   the brand's zone, to the people of stage 1 (D-NTF-07).
 * - `InAppOnly`: stage 1's people get an in-app notice at once, no mail, no
 *   push and no further stage.
 * - `Off`: nothing is recorded or sent.
 */
#[TypeScript]
enum NoticeDelivery: string
{
    case Chain = 'chain';
    case DailySummary = 'daily_summary';
    case InAppOnly = 'in_app_only';
    case Off = 'off';

    public function label(): string
    {
        return match ($this) {
            self::Chain => __('Chain'),
            self::DailySummary => __('Daily summary'),
            self::InAppOnly => __('In-app only'),
            self::Off => __('Off'),
        };
    }
}
