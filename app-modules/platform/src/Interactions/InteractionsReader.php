<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Platform\Data\Interactions\CommentData;
use Konventix\Platform\Data\Interactions\CommentPageData;
use Konventix\Platform\Data\Interactions\SubjectInteractionsData;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Enums\InteractionKind;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Users\OpenableProfiles;
use Konventix\Platform\Users\UserDirectory;
use UnexpectedValueException;

/**
 * Everything a page needs to render interactions, in as few queries as a
 * page of comments allows: one for the roots, one for their replies, one for
 * the viewer's likes, one for handles. Pages embed the first page in their
 * props (SSR); "load more" asks the JSON endpoint with the cursor.
 *
 * Roots are ordered oldest first; a root that is hidden or removed still
 * shows (as a placeholder) while it has visible replies. A pending comment
 * is shown to its own author only, with the premoderation notice.
 */
final class InteractionsReader
{
    public const int PAGE_SIZE = 20;

    public function commentPage(Subject $subject, ?Authenticatable $viewer, ?string $cursor = null): CommentPageData
    {
        $viewerId = $viewer === null ? null : (string) $viewer->getAuthIdentifier();
        $shown = static function (Builder $query) use ($viewerId): void {
            $query->where('state', CommentState::Visible);

            if ($viewerId !== null) {
                $query->orWhere(fn (Builder $own) => $own->where('state', CommentState::Pending)->where('author_user_id', $viewerId));
            }
        };

        $page = InteractionComment::query()
            ->forTarget($subject->module(), $subject->typeKey(), $subject->id)
            ->whereNull('parent_id')
            ->where(function (Builder $query) use ($shown): void {
                $shown($query);
                $query->orWhereExists(fn ($replies) => $replies
                    ->from('interaction_comments as replies')
                    ->whereColumn('replies.parent_id', 'interaction_comments.id')
                    ->where('replies.state', CommentState::Visible->value));
            })
            ->orderBy('created_at')
            ->orderBy('id')
            // A name no request carries: given a null cursor, the paginator
            // would otherwise read `?cursor=` from the request itself and
            // trust the very value `validCursor()` just refused.
            ->cursorPaginate(self::PAGE_SIZE, ['*'], '_interactions_cursor', self::validCursor($cursor));

        $roots = collect($page->items());
        $replies = $roots->isEmpty() ? collect() : InteractionComment::query()
            ->whereIn('parent_id', $roots->pluck('id')->all())
            ->where($shown)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $comments = $roots->flatMap(fn (InteractionComment $root): array => [$root, ...$replies->where('parent_id', $root->id)->values()->all()]);
        $mode = $subject->commentMode();

        return new CommentPageData(
            comments: $this->present($comments, $subject, $viewer),
            nextCursor: $page->nextCursor()?->encode(),
            mode: $mode,
            canComment: $viewer !== null && $mode !== CommentMode::Off && $subject->canInteract($viewer),
            signedIn: $viewer !== null,
            total: $this->counter($subject)['comment_count'],
        );
    }

    /**
     * A cursor comes from the client (guests included): one that does not
     * decode to this query's `created_at`/`id` pair, or names values the
     * database cannot compare, starts at the first page instead of failing.
     */
    private static function validCursor(?string $cursor): ?Cursor
    {
        $decoded = $cursor === null ? null : Cursor::fromEncoded($cursor);

        if ($decoded === null) {
            return null;
        }

        try {
            $createdAt = $decoded->parameter('created_at');
            $id = $decoded->parameter('id');
        } catch (UnexpectedValueException) {
            return null;
        }

        if (! is_string($createdAt) || ! is_string($id) || ! Str::isUlid($id) || preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(\.\d{1,6})?([+-]\d{2}(:?\d{2})?|Z)?$/', $createdAt) !== 1 || strtotime($createdAt) === false) {
            return null;
        }

        return $decoded;
    }

    public function summary(Subject $subject, ?Authenticatable $viewer): SubjectInteractionsData
    {
        $counter = $this->counter($subject);
        $canInteract = $viewer !== null && $subject->canInteract($viewer);
        $showComments = $subject->commentMode() !== CommentMode::Off || $counter['comment_count'] > 0;

        return new SubjectInteractionsData(
            module: $subject->module(),
            type: $subject->typeKey(),
            id: $subject->id,
            reactionCount: $counter['reaction_count'],
            hasReacted: $viewer !== null && DB::table('interaction_reactions')
                ->where('user_id', (string) $viewer->getAuthIdentifier())
                ->where('module', $subject->module())->where('subject_type', $subject->typeKey())->where('subject_id', $subject->id)
                ->exists(),
            canReact: $canInteract && $subject->allows(InteractionKind::React),
            canReport: $canInteract && $subject->allows(InteractionKind::Report),
            comments: $showComments ? $this->commentPage($subject, $viewer) : null,
        );
    }

    public function presentComment(InteractionComment $comment, Subject $subject, ?Authenticatable $viewer): CommentData
    {
        return $this->present(collect([$comment]), $subject, $viewer)[0];
    }

    /**
     * Like and visible-comment counts for many subjects of one type — a grid
     * of thumbnails, a list of galleries. Missing rows count zero.
     *
     * @param  list<string>  $ids
     * @return array<string, array{reactions: int, comments: int}>
     */
    public function counts(string $module, string $type, array $ids): array
    {
        $rows = DB::table('interaction_subject_counters')
            ->where('module', $module)->where('subject_type', $type)->whereIn('subject_id', $ids)
            ->get(['subject_id', 'reaction_count', 'comment_count'])
            ->keyBy('subject_id');

        $counts = [];

        foreach ($ids as $id) {
            $row = $rows->get($id);
            $counts[$id] = ['reactions' => (int) ($row->reaction_count ?? 0), 'comments' => (int) ($row->comment_count ?? 0)];
        }

        return $counts;
    }

    /**
     * Open reports per subject, for console lists (plain reads, any host).
     * Subjects without a counter row are absent from the answer.
     *
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    public function openReports(string $module, string $type, array $ids): array
    {
        return DB::table('interaction_subject_counters')
            ->where('module', $module)->where('subject_type', $type)->whereIn('subject_id', $ids)
            ->pluck('open_report_count', 'subject_id')
            ->map(static fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * Pending and total comments on one subject, for a console page (no
     * ambient brand there: plain table reads).
     *
     * @return array{pending: int, total: int}
     */
    public function commentTally(string $module, string $type, string $id): array
    {
        $comments = DB::table('interaction_comments')->where('module', $module)->where('subject_type', $type)->where('subject_id', $id);

        return [
            'pending' => (clone $comments)->where('state', CommentState::Pending->value)->count(),
            'total' => $comments->count(),
        ];
    }

    /**
     * Pending comments of one module across the given brands, a console
     * badge. Plain table read: the operator host resolves no brand.
     *
     * @param  list<string>  $brandIds
     */
    public function pendingCount(string $module, array $brandIds): int
    {
        return DB::table('interaction_comments')
            ->where('module', $module)
            ->whereIn('brand_id', $brandIds)
            ->where('state', CommentState::Pending->value)
            ->count();
    }

    /**
     * @param  Collection<int, InteractionComment>  $comments
     * @return list<CommentData>
     */
    private function present(Collection $comments, Subject $subject, ?Authenticatable $viewer): array
    {
        $viewerId = $viewer === null ? null : (string) $viewer->getAuthIdentifier();
        $authorIds = array_values(array_unique(array_filter(
            $comments->map(static fn (InteractionComment $comment): ?string => $comment->author_user_id)->all(),
        )));
        $handles = app()->bound(UserDirectory::class) ? app(UserDirectory::class)->handlesFor($authorIds) : [];
        $liked = $viewerId === null ? [] : DB::table('interaction_reactions')
            ->where('user_id', $viewerId)
            ->where('module', InteractionComment::PLATFORM_MODULE)
            ->where('subject_type', InteractionComment::COMMENT_TYPE)
            ->whereIn('subject_id', $comments->pluck('id')->all())
            ->pluck('subject_id')
            ->all();
        $profiles = app(ModuleGate::class)->isActiveForBrand('community', $subject->brandId);
        $ownerId = $subject->ownerId();
        $openable = OpenableProfiles::among(array_keys($handles), $viewer, $profiles);

        return array_values($comments->map(function (InteractionComment $comment) use ($viewerId, $handles, $liked, $openable, $ownerId): CommentData {
            $shown = $comment->state === CommentState::Visible || ($comment->state === CommentState::Pending && $comment->author_user_id === $viewerId);
            $handle = $shown && $comment->author_user_id !== null ? ($handles[$comment->author_user_id] ?? null) : null;
            $isMine = $viewerId !== null && $comment->author_user_id === $viewerId;

            return new CommentData(
                id: $comment->id,
                parentId: $comment->parent_id,
                body: $shown ? $comment->body : null,
                state: $comment->state,
                authorHandle: $handle,
                // `/u/{handle}` exists only where Community is on and only for a profile this viewer may open.
                authorProfileUrl: $handle !== null && isset($openable[(string) $comment->author_user_id]) ? url('/u/'.$handle) : null,
                authorDeleted: $shown && $comment->author_user_id === null,
                postedAt: $comment->created_at?->toIso8601String() ?? now()->toIso8601String(),
                isMine: $isMine,
                canDelete: $shown && $viewerId !== null && ($isMine || $ownerId === $viewerId),
                reactionCount: (int) $comment->reaction_count,
                hasReacted: in_array($comment->id, $liked, true),
            );
        })->all());
    }

    /**
     * @return array{reaction_count: int, comment_count: int}
     */
    private function counter(Subject $subject): array
    {
        $row = DB::table('interaction_subject_counters')
            ->where('module', $subject->module())->where('subject_type', $subject->typeKey())->where('subject_id', $subject->id)
            ->first(['reaction_count', 'comment_count']);

        return ['reaction_count' => (int) ($row->reaction_count ?? 0), 'comment_count' => (int) ($row->comment_count ?? 0)];
    }
}
