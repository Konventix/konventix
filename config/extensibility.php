<?php

declare(strict_types=1);

return [
    'api' => [
        // ADR-0073 point 7: limits are configuration, keyed per token.
        'per_minute' => (int) env('KONVENTIX_API_PER_MINUTE', 600),
        'import_per_minute' => (int) env('KONVENTIX_API_IMPORT_PER_MINUTE', 60),
    ],
];
