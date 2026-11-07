<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Konventix\Platform\Actions\Interactions\ApproveComment;
use Konventix\Platform\Actions\Interactions\HideComment;
use Konventix\Platform\Actions\Interactions\RemoveComment;
use Konventix\Platform\Actions\Interactions\ResolveReport;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Data\Interactions\ModerationRowData;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Enums\ReportResolution;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\ModerationQueue;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Queries\ModerationCommentsQuery;

/**
 * Operator console: the one moderation queue across every module's subjects
 * (ADR-0076, D-INT-07) — reported targets and pending comments. Brand-bound
 * with an optional event filter that does not default from the selection:
 * a comment on an event-less subject must show too (ruling C3).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class ModerationController
{
    use HasDataTableQuery;

    public function index(Request $request, ModerationQueue $queue, Subjects $subjects, BrandUrl $brandUrl, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->query(ModerationCommentsQuery::class);

        $scope = app(ConsoleScope::class);
        $brandIds = $scope->brandIds();
        abort_if($brandIds === [], 404);

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: [], default: 'since');
        $filters = [
            'kind' => $this->resolveFilters($request, ['kind' => ['reports', 'pending']])['kind'] ?? 'reports',
            'brand' => $this->resolveBrandFilter($request),
            'event' => $this->resolveFilters($request, ['event' => null])['event'],
        ];

        if ($filters['kind'] === 'pending') {
            $page = $queue->pending($brandIds, $filters['brand'], $filters['event'], $perPage);
            $rows = $this->pendingRows($page->items(), $subjects, $brandUrl);
        } else {
            $page = $queue->reports($brandIds, $filters['brand'], $filters['event'], $perPage);
            $rows = $this->reportRows($page->items(), $subjects, $brandUrl);
        }

        return Inertia::render('admin/moderation/Index', [
            // map-ok: the rows are `ModerationRowData` already; this only serializes them into the paginator's own envelope.
            'rows' => [...$page->toArray(), 'data' => array_map(static fn (ModerationRowData $row): array => $row->toArray(), $rows)],
            'brands' => $this->brandOptions(),
            'events' => app(ConsoleEventSources::class)->eventsFor($filters['brand']),
            'filters' => $this->currentFilters($request, $sort, $perPage, $filters),
        ]);
    }

    public function moderate(Request $request, string $comment, string $verb, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $dispatcher->query(ModerationCommentsQuery::class)->find($comment);
        abort_if($model === null, 404);

        $moderator = (string) $request->user()?->getKey();

        try {
            match ($verb) {
                'approve' => $dispatcher->dispatch(ApproveComment::class, $model, $moderator),
                'hide' => $dispatcher->dispatch(HideComment::class, $model, $moderator),
                'remove' => $dispatcher->dispatch(RemoveComment::class, $model, $moderator),
                default => abort(404),
            };
        } catch (InteractionRefused $refused) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $refused->getMessage()]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => match ($verb) {
            'approve' => __('Comment approved.'),
            'hide' => __('Comment hidden.'),
            default => __('Comment removed.'),
        }]);

        return back();
    }

    public function resolve(Request $request, string $module, string $type, string $id, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->query(ModerationCommentsQuery::class);

        $brandId = $request->input('brand_id');
        abort_unless(is_string($brandId) && $this->inScope($brandId), 404);

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['upheld', 'dismissed'])],
            'resolution' => ['required', Rule::enum(ReportResolution::class)],
            'reason' => ['nullable', 'string', 'max:255', 'regex:/\S/'],
            'fields' => ['nullable', 'array'],
            'fields.*' => ['string', 'max:32'],
        ]);

        // The middleware trims a blank note to null; a reason that was sent
        // but is blank is no reason (RemoveMessage refuses it), so refuse
        // it here instead of letting the action fall back to its default.
        if ($request->exists('reason') && ($validated['reason'] ?? null) === null) {
            throw ValidationException::withMessages(['reason' => __('Give a reason or leave the field out.')]);
        }

        try {
            $result = $dispatcher->dispatch(
                ResolveReport::class,
                $brandId,
                $module,
                $type,
                $id,
                ReportState::from((string) $validated['decision']),
                ReportResolution::from((string) $validated['resolution']),
                (string) $request->user()?->getKey(),
                $validated['reason'] ?? null,
                array_values($validated['fields'] ?? []),
            );
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['resolution' => __('That decision does not fit this report.')]);
        }

        Inertia::flash('toast', $result['skippedFields'] === []
            ? ['type' => 'success', 'message' => __('Reports closed.')]
            : ['type' => 'warning', 'message' => __('Reports closed. Not reset, because they are outside your reach for this person: :fields.', ['fields' => implode(', ', $result['skippedFields'])])]);

        return back();
    }

    private function inScope(string $brandId): bool
    {
        return in_array($brandId, app(ConsoleScope::class)->brandIds(), true);
    }

    /**
     * @param  array<int, InteractionComment>  $comments
     * @return array<int, ModerationRowData>
     */
    private function pendingRows(array $comments, Subjects $subjects, BrandUrl $brandUrl): array
    {
        $bases = $this->bases($brandUrl, array_values(array_map(static fn (InteractionComment $comment): string => $comment->brand_id, $comments)));
        $names = app(ConsoleScope::class)->brandNames();

        return array_map(fn (InteractionComment $comment): ModerationRowData => $this->row(
            $comment->id,
            'pending',
            $comment->brand_id,
            $names[$comment->brand_id] ?? '—',
            $bases[$comment->brand_id] ?? null,
            $comment,
            ModerationQueue::COMMENT_MODULE,
            ModerationQueue::COMMENT_TYPE,
            $comment->id,
            [],
            $comment->report_count,
            (string) $comment->created_at?->toIso8601String(),
            $subjects,
        ), $comments);
    }

    /**
     * @param  array<int, object{brand_id: string, module: string, subject_type: string, subject_id: string, report_count: int|string, first_reported_at: string, reasons: string}>  $targets
     * @return array<int, ModerationRowData>
     */
    private function reportRows(array $targets, Subjects $subjects, BrandUrl $brandUrl): array
    {
        $bases = $this->bases($brandUrl, array_values(array_map(static fn (object $target): string => $target->brand_id, $targets)));
        $names = app(ConsoleScope::class)->brandNames();

        $commentIds = [];

        foreach ($targets as $target) {
            if ($this->isCommentTarget($target->module, $target->subject_type)) {
                $commentIds[] = $target->subject_id;
            }
        }

        $comments = app(ActionDispatcher::class)->query(ModerationCommentsQuery::class)->whereKey($commentIds)->get()->keyBy('id');

        return array_map(function (object $target) use ($subjects, $bases, $names, $comments): ModerationRowData {
            $isComment = $this->isCommentTarget($target->module, $target->subject_type);
            $reasons = array_values(array_filter(array_map(
                static fn (string $value): ?ReportReason => ReportReason::tryFrom($value),
                explode(',', $target->reasons),
            )));

            return $this->row(
                $target->brand_id.':'.$target->module.':'.$target->subject_type.':'.$target->subject_id,
                'report',
                $target->brand_id,
                $names[$target->brand_id] ?? '—',
                $bases[$target->brand_id] ?? null,
                $isComment ? $comments->get($target->subject_id) : null,
                $target->module,
                $target->subject_type,
                $target->subject_id,
                $reasons,
                (int) $target->report_count,
                Carbon::parse($target->first_reported_at)->toIso8601String(),
                $subjects,
                $isComment,
            );
        }, $targets);
    }

    private function isCommentTarget(string $module, string $type): bool
    {
        return ModerationQueue::isCommentTarget($module, $type);
    }

    /**
     * @param  list<string>  $brandIds
     * @return array<string, string>
     */
    private function bases(BrandUrl $brandUrl, array $brandIds): array
    {
        return $brandUrl->basesFor(app(ConsoleScope::class)->brands()->whereIn('id', $brandIds));
    }

    /**
     * @param  list<ReportReason>  $reasons
     */
    private function row(string $key, string $kind, string $brandId, string $brandName, ?string $base, ?InteractionComment $comment, string $module, string $type, string $id, array $reasons, int $reportCount, string $since, Subjects $subjects, bool $isComment = true): ModerationRowData
    {
        // A comment's subject is what it sits on; any other target is the subject itself.
        $describedModule = $comment !== null ? $comment->module : $module;
        $describedType = $comment !== null ? $comment->subject_type : $type;
        $describedId = $comment !== null ? $comment->subject_id : $id;
        $description = $isComment && $comment === null
            ? null
            : $subjects->forModeration($describedModule, $describedType, $describedId, $brandId)?->describe();

        return new ModerationRowData(
            key: $key,
            kind: $kind,
            brandId: $brandId,
            brandName: $brandName,
            source: Str::headline($describedModule),
            subjectLabel: $description === null ? __('Unavailable subject') : $description->label,
            subjectUrl: $description !== null && $description->url !== null && $base !== null ? $base.$description->url : null,
            thumbnailUrl: $description?->thumbnailUrl,
            excerpt: $comment !== null
                ? Str::limit($comment->body, 280)
                : ($description?->excerpt === null ? null : Str::limit($description->excerpt, 280)),
            reasons: $reasons,
            reportCount: $reportCount,
            since: $since,
            module: $module,
            type: $type,
            id: $id,
            commentId: $comment?->id,
            commentState: $comment?->state,
            removable: $comment === null && $description !== null && $description->removable,
            removeLabel: $description?->removeLabel,
            resettableFields: $description->resettable ?? [],
        );
    }
}
