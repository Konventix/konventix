<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Open unpaid registrations per person and type
    |--------------------------------------------------------------------------
    |
    | #693 (review S3): how many registrations of one `instant` type a person
    | may hold open and unpaid at the same time. Abandoned, expired, lapsed,
    | cancelled and paid registrations do not count. A person buying a ticket
    | per friend on a type limited to one per registration needs at least
    | that many, so the operator may raise it; 0 switches the cap off.
    |
    */

    'max_open_unpaid_per_type' => (int) env('REGISTRATION_MAX_OPEN_UNPAID_PER_TYPE', 5),
];
