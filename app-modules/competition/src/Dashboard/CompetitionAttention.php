<?php

declare(strict_types=1);

namespace Konventix\Competition\Dashboard;

use Carbon\CarbonImmutable;
use Konventix\Competition\Providers\CompetitionServiceProvider;
use Konventix\Competition\Queries\OpenDisputesQuery;
use Konventix\Competition\Queries\UnverifiedScoresQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Dashboard\AttentionItem;
use Konventix\Platform\Dashboard\AttentionProvider;
use Konventix\Platform\Modules\ModuleGate;

/**
 * Competition's lines in the console dashboard's "needs attention" list
 * (ADR-0015 step 4, addendum §7): per running tournament its open disputes,
 * always a warning because a disputed match holds its bracket; per
 * leaderboard stage its unconfirmed scores, a warning once the oldest has
 * waited `SCORES_WARN_AFTER_MINUTES`. Both link to the desk on the
 * stage in question (a dispute's: that of the oldest). One grouped read each across the selected brands with
 * Competition on. Registered at boot into a singleton: everything
 * request-bound is resolved inside `items()`.
 */
final class CompetitionAttention implements AttentionProvider
{
    public const int SCORES_WARN_AFTER_MINUTES = 30;

    public function module(): string
    {
        return CompetitionServiceProvider::moduleName();
    }

    public function query(): string
    {
        return OpenDisputesQuery::class;
    }

    public function items(Actor $actor, array $brandIds): array
    {
        $gate = app(ModuleGate::class);
        $active = array_values(array_filter(
            $brandIds,
            static fn (string $brandId): bool => $gate->isActiveForBrand(CompetitionServiceProvider::moduleName(), $brandId),
        ));

        if ($active === []) {
            return [];
        }

        $dispatcher = app(ActionDispatcher::class)->as($actor);
        $items = [];

        foreach ($dispatcher->query(OpenDisputesQuery::class, $active)->toBase()->get() as $row) {
            $items[] = new AttentionItem(
                key: "competition.disputes.{$row->competition_id}",
                label: __('Open disputes: :competition', ['competition' => (string) $row->competition_name]),
                count: (int) $row->disputes,
                oldestAt: CarbonImmutable::parse((string) $row->oldest_at, 'UTC'),
                url: route('admin.competitions.desk', ['competition' => $row->competition_id, 'stage' => $row->stage_id], absolute: false),
                severity: AttentionItem::SEVERITY_WARNING,
            );
        }

        $warnBefore = CarbonImmutable::now()->subMinutes(self::SCORES_WARN_AFTER_MINUTES);

        foreach ($dispatcher->query(UnverifiedScoresQuery::class, $active)->toBase()->get() as $row) {
            $oldestAt = CarbonImmutable::parse((string) $row->oldest_at, 'UTC');

            $items[] = new AttentionItem(
                key: "competition.scores.{$row->stage_id}",
                label: __('Unconfirmed scores: :competition, :stage', [
                    'competition' => (string) $row->competition_name,
                    'stage' => (string) $row->stage_name,
                ]),
                count: (int) $row->entries,
                oldestAt: $oldestAt,
                url: route('admin.competitions.desk', ['competition' => $row->competition_id, 'stage' => $row->stage_id], absolute: false),
                severity: $oldestAt->lessThan($warnBefore) ? AttentionItem::SEVERITY_WARNING : AttentionItem::SEVERITY_INFO,
            );
        }

        return $items;
    }
}
