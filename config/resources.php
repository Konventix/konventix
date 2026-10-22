<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Row hold length
    |--------------------------------------------------------------------------
    |
    | Row tickets (ADR-0090, design §6.2, interpretation I1): the checkout
    | holds a whole fitting row for this many minutes while an `instant` type
    | without approval waits for its payment; the payment confirms it, and the
    | `resources:expire-holds` sweep releases every place of a row whose
    | payment never came. The cart's own end (20 minutes from its last touch,
    | 60 once checked out) usually releases the row earlier, through the
    | cancellation it already causes. A hold that ran out before the money
    | arrived is taken again at confirmation, the same row if it is still
    | empty (R1). Approval, invoice and deferred types hold without a clock.
    |
    */

    'row_hold_minutes' => (int) env('RESOURCES_ROW_HOLD_MINUTES', 30),

];
