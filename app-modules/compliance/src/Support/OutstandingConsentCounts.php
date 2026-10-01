<?php

declare(strict_types=1);

namespace Konventix\Compliance\Support;

use Konventix\Compliance\Models\Consent;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Brands\BrandMemberLookup;
use Konventix\Platform\Models\Brand;

/**
 * Per required version, how many members of a brand hold no live consent to
 * it: the people the consent gate would stop at first login. "Required" is
 * `OutstandingConsents::requiredForSignup()` — published, requires consent,
 * effective — so a version that has not taken effect yet counts for nobody.
 */
final class OutstandingConsentCounts
{
    /**
     * @return list<array{policy: string, version: string, count: int}>
     */
    public function for(Brand $brand): array
    {
        return app(BrandContext::class)->withBrand($brand, function () use ($brand): array {
            $versions = app(OutstandingConsents::class)->requiredForSignup();

            if ($versions->isEmpty()) {
                return [];
            }

            $members = app(BrandMemberLookup::class)->userIdsOf((string) $brand->getKey());
            $rows = [];

            foreach ($versions as $version) {
                $covered = 0;

                foreach (array_chunk($members, 1000) as $chunk) {
                    $covered += Consent::query()
                        ->where('policy_version_id', $version->getKey())
                        ->whereNull('withdrawn_at')
                        ->whereIn('subject_id', $chunk)
                        ->distinct()->count('subject_id');
                }

                $rows[] = ['policy' => $version->policy->slug, 'version' => $version->version, 'count' => count($members) - $covered];
            }

            return $rows;
        });
    }
}
