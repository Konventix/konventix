<?php

declare(strict_types=1);

namespace Konventix\Community\Dashboard;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Konventix\Community\Models\Message;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Dashboard\CountsPerBucket;
use Konventix\Platform\Dashboard\DashboardPeriod;
use Konventix\Platform\Dashboard\InteractionActivity;

/**
 * One brand's community activity for the dashboard (step-5 §6, R72): posts
 * per bucket — lines (Community's own table) plus visible comments on
 * community subjects (Platform's interaction service, the kernel) — and the
 * period's active members, each person once across lines, visible comments
 * and reactions.
 */
final class ActivityPerBucket
{
    public const string MODULE = 'community';

    public function __construct(private readonly InteractionActivity $interactions) {}

    /**
     * @param  Builder<Message>  $messages  CommunityActivityQuery's builder
     * @param  Actor  $actor  the reader the Query was asked for; Platform
     *                        narrows the interaction rows to their console
     *                        scope (#560)
     * @return array{posts: array<string, int>, active: int}
     */
    public function forBrand(Builder $messages, Actor $actor, string $brandId, DashboardPeriod $period): array
    {
        $lines = (clone $messages)->where('community_messages.brand_id', $brandId);
        $comments = $this->interactions->visibleComments($actor, $brandId, self::MODULE);
        $reactions = $this->interactions->reactions($actor, $brandId, self::MODULE);

        $posts = CountsPerBucket::of($lines, 'created_at', $period);

        foreach (CountsPerBucket::of($comments, 'created_at', $period) as $bucket => $count) {
            $posts[$bucket] = ($posts[$bucket] ?? 0) + $count;
        }

        ksort($posts);

        $within = fn (Builder $rows, string $column): Builder => (clone $rows)
            ->where($column, '>=', $period->start->utc())
            ->where($column, '<', $period->end->utc());

        $people = $within($lines, 'community_messages.created_at')->toBase()->whereNotNull('author_user_id')->select('author_user_id as person')
            ->union($within($comments, 'created_at')->toBase()->whereNotNull('author_user_id')->select('author_user_id as person'))
            ->union($within($reactions, 'created_at')->toBase()->select('user_id as person'));

        $active = (int) DB::query()->fromSub($people, 'people')->count();

        return ['posts' => $posts, 'active' => $active];
    }
}
