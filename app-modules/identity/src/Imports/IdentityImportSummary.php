<?php

declare(strict_types=1);

namespace Konventix\Identity\Imports;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Konventix\Identity\Actions\Imports\ImportAccount;
use Konventix\Identity\Profile\PlaceholderEmail;
use Konventix\Platform\Imports\ImportSummaryContributor;

final class IdentityImportSummary implements ImportSummaryContributor
{
    public function key(): string
    {
        return 'accounts';
    }

    /**
     * @return array{imported: int, withSteam: int, placeholders: int}
     */
    public function summarize(string $brandId, CarbonInterface $since): array
    {
        $imported = DB::table('external_references as r')
            ->where('r.entity_type', ImportAccount::ENTITY)
            ->where('r.brand_id', $brandId);

        return [
            'imported' => (clone $imported)->count(),
            'withSteam' => (clone $imported)
                ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('social_identities as s')->whereColumn('s.user_id', 'r.entity_id')->where('s.provider', 'steam'))
                ->count(),
            'placeholders' => (clone $imported)
                ->join('users as u', 'u.id', '=', 'r.entity_id')
                ->where('u.email', 'like', '%@'.PlaceholderEmail::DOMAIN)
                ->count(),
        ];
    }
}
