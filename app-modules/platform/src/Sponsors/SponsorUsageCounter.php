<?php

declare(strict_types=1);

namespace Konventix\Platform\Sponsors;

/**
 * One module's count of the records that name a sponsor (competition
 * sponsors and prizes design D-CSP-08) — what keeps Sponsoring from deleting
 * a sponsor a competition prize still shows. Tagged with
 * {@see SponsorUsage::TAG} in the counting module's provider; Sponsoring
 * asks `SponsorUsage` and never reads the counting module's tables
 * (ADR-0004), the direction `Blocks\BlockReferences` set for page blocks.
 *
 * Runs on any host: escape `BrandScope` and pin the brand you are given
 * (`.ai/rules/app-modules-src.md`).
 */
interface SponsorUsageCounter
{
    /**
     * An English catalog key with plural forms and a `:count` placeholder,
     * e.g. `{1} Named by :count prize|[0,*] Named by :count prizes`. The
     * counting module ships its German line.
     */
    public function label(): string;

    public function count(string $brandId, string $sponsorId): int;
}
