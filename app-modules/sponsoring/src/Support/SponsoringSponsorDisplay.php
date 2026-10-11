<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Support;

use Carbon\CarbonInterface;
use Konventix\Platform\Data\SponsorChoiceData;
use Konventix\Platform\Data\SponsorDisplayData;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Sponsors\SponsorDisplay;
use Konventix\Sponsoring\Data\PublicSponsorData;
use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Providers\SponsoringServiceProvider;
use Konventix\Sponsoring\Queries\VisibleSponsors;

/**
 * Sponsoring's answer to Platform's `SponsorDisplay` (competition sponsors
 * and prizes design D-CSP-04): what Competition's prize form may offer and
 * what its pages may show. The visibility rule stays `VisibleSponsors`'
 * (D-SPO-04), the logos `PublicSponsors`' — a sponsor whose light logo no
 * longer resolves is left out, as on every other surface.
 *
 * Asked from any host, so the brand is always the caller's and the module
 * gate is asked for it explicitly (`isActiveForBrand()`, never the ambient
 * brand): with Sponsoring off for the brand the answer is "nothing".
 */
final class SponsoringSponsorDisplay implements SponsorDisplay
{
    public function __construct(
        private readonly ModuleGate $gate,
        private readonly VisibleSponsors $visible,
        private readonly PublicSponsors $public,
    ) {}

    public function choices(string $brandId): array
    {
        if (! $this->isOn($brandId)) {
            return [];
        }

        $choices = Sponsor::withoutBrandScope()
            ->forBrand($brandId)
            ->orderBy('name')
            ->get()
            ->map(fn (Sponsor $sponsor): SponsorChoiceData => new SponsorChoiceData(
                id: (string) $sponsor->getKey(),
                name: $sponsor->name,
                active: $sponsor->active,
            ))
            ->all();

        return array_values($choices);
    }

    public function forIds(string $brandId, string $eventId, array $sponsorIds, CarbonInterface $now): array
    {
        if ($sponsorIds === [] || ! $this->isOn($brandId)) {
            return [];
        }

        $display = [];

        foreach ($this->public->of($this->visible->amongForEvent($brandId, $eventId, $sponsorIds, $now)) as $sponsor) {
            $display[$sponsor->id] = $this->toDisplay($sponsor);
        }

        return $display;
    }

    public function forCompetitions(string $brandId, string $eventId, array $competitionIds, CarbonInterface $now): array
    {
        $result = array_fill_keys($competitionIds, []);

        if ($competitionIds === [] || ! $this->isOn($brandId)) {
            return $result;
        }

        foreach ($this->visible->forCompetitions($brandId, $eventId, $competitionIds, $now) as $competitionId => $sponsors) {
            $result[$competitionId] = array_map($this->toDisplay(...), $this->public->of($sponsors));
        }

        return $result;
    }

    private function isOn(string $brandId): bool
    {
        return $this->gate->isActiveForBrand(SponsoringServiceProvider::moduleName(), $brandId);
    }

    private function toDisplay(PublicSponsorData $sponsor): SponsorDisplayData
    {
        return new SponsorDisplayData(
            id: $sponsor->id,
            name: $sponsor->name,
            url: $sponsor->url,
            logoUrl: $sponsor->logoUrl,
            logoDarkUrl: $sponsor->logoDarkUrl,
        );
    }
}
