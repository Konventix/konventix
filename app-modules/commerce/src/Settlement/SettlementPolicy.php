<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Carbon\CarbonInterface;

/**
 * ADR-0081: an order's route and the deadline that follows from it — the one
 * answer pay pages, mails and sweeps read.
 *
 * `route` is one of `hosted`, `bank_transfer`, `on_site`, `manual`,
 * `invoice`. `endsAt` is the moment the order stops being payable (or, for
 * an unenforced route, is due), null when there is none. `enforced` says
 * whether a sweep really cancels the order at that moment.
 */
final readonly class SettlementPolicy
{
    public function __construct(
        public string $route,
        public ?CarbonInterface $endsAt,
        public bool $enforced,
    ) {}
}
