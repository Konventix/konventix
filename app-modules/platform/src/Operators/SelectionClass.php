<?php

declare(strict_types=1);

namespace Konventix\Platform\Operators;

/**
 * D-SEL-02: how an admin page relates to the console selection bar
 * (0.17.0 spec §6). Every admin controller names exactly one, through
 * `ConsoleSelectionClass`.
 */
enum SelectionClass: string
{
    /** Operator-wide; the selection does not apply. */
    case OperatorLevel = 'operator';

    /** Lists one brand's records; the brand selection is the default. */
    case BrandBound = 'brand';

    /** Lists one event's records; brand and event selection are defaults. */
    case EventBound = 'event';

    /** The URL carries `{event}`; the page is addressed, not filtered. */
    case EventAddressed = 'event-addressed';
}
