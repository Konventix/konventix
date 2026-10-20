<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\ApproveComment;
use Konventix\Platform\Actions\Interactions\HideComment;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Actions\Interactions\RemoveComment;
use Konventix\Platform\Actions\Interactions\ReportComment;
use Konventix\Platform\Actions\Interactions\ReportSubject;
use Konventix\Platform\Actions\Interactions\ResolveReport;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Enums\ReportResolution;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Events\CommentModerated;
use Konventix\Platform\Events\ReportResolved;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Interactions\SubjectTypeRegistry;

it('approves a pending comment into the count and hides it out again', function (): void {
    $this->withBrand();
    Event::fake([CommentModerated::class]);
    $subject = interactionsSubject((string) Str::ulid(), CommentMode::Premoderated);
    $comment = app(PostComment::class)->handle($subject, User::factory()->create(), 'Hold me');
    $moderator = (string) Str::ulid();

    app(ApproveComment::class)->handle($comment, $moderator);
    $counted = DB::table('interaction_subject_counters')->where('subject_id', $subject->id)->value('comment_count');
    app(HideComment::class)->handle($comment->refresh(), $moderator);

    expect($counted)->toBe(1)
        ->and($comment->refresh()->state)->toBe(CommentState::Hidden)
        ->and($comment->moderated_by_user_id)->toBe($moderator)
        ->and(DB::table('interaction_subject_counters')->where('subject_id', $subject->id)->value('comment_count'))->toBe(0);
    Event::assertDispatchedTimes(CommentModerated::class, 2);
});

it('never brings a removed comment back', function (): void {
    $this->withBrand();
    $subject = interactionsSubject((string) Str::ulid());
    $comment = app(PostComment::class)->handle($subject, User::factory()->create(), 'Gone');
    app(RemoveComment::class)->handle($comment, (string) Str::ulid());

    expect(fn () => app(ApproveComment::class)->handle($comment->refresh(), (string) Str::ulid()))->toThrow(InteractionRefused::class);
});

it('resolves every open report on a comment at once and hides it when upheld', function (): void {
    $brand = $this->withBrand();
    Event::fake([ReportResolved::class]);
    $subject = interactionsSubject((string) Str::ulid());
    $comment = app(PostComment::class)->handle($subject, User::factory()->create(), 'Rude');
    foreach (range(1, 3) as $ignored) {
        app(ReportComment::class)->handle($comment, $subject, User::factory()->create(), ReportReason::Abuse, null);
    }

    $closed = app(ResolveReport::class)->handle((string) $brand->getKey(), 'platform', 'comment', $comment->id, ReportState::Upheld, ReportResolution::Hidden, (string) Str::ulid());

    expect($closed['closed'])->toBe(3)
        ->and($comment->refresh()->state)->toBe(CommentState::Hidden)
        ->and($comment->report_count)->toBe(0)
        ->and(DB::table('interaction_reports')->where('state', 'upheld')->where('resolution', 'hidden')->count())->toBe(3)
        ->and(app(ResolveReport::class)->handle((string) $brand->getKey(), 'platform', 'comment', $comment->id, ReportState::Dismissed, ReportResolution::None, (string) Str::ulid())['closed'])->toBe(0);
    Event::assertDispatchedTimes(ReportResolved::class, 1);
});

it('removes the subject through its type when a report on it is upheld that way', function (): void {
    $brand = $this->withBrand();
    $id = (string) Str::ulid();
    $type = interactionsFakeSubjectType([$id], [$id]);
    app(SubjectTypeRegistry::class)->register($type);
    $subject = app(Subjects::class)->resolve('fixture', 'thing', $id, null);
    app(ReportSubject::class)->handle($subject, User::factory()->create(), ReportReason::Illegal, null);

    app(ResolveReport::class)->handle((string) $brand->getKey(), 'fixture', 'thing', $id, ReportState::Upheld, ReportResolution::SubjectRemoved, (string) Str::ulid(), 'Illegal');

    expect($type->removed)->toBe([$id])
        ->and(DB::table('interaction_reports')->where('subject_id', $id)->where('state', 'upheld')->where('resolution', 'subject_removed')->count())->toBe(1)
        ->and(DB::table('interaction_subject_counters')->where('subject_id', $id)->value('open_report_count'))->toBe(0);
});

it('closes the reports before the module removes the subject and leaves no counter row behind', function (): void {
    $brand = $this->withBrand();
    $id = (string) Str::ulid();
    $fake = interactionsFakeSubjectType([$id], [$id]);
    app(SubjectTypeRegistry::class)->register($fake);
    $subject = app(Subjects::class)->resolve('fixture', 'thing', $id, null);
    app(ReportSubject::class)->handle($subject, User::factory()->create(), ReportReason::Illegal, null);

    $seen = [];
    $purging = Mockery::mock($fake);
    $purging->shouldReceive('module')->andReturn('fixture');
    $purging->shouldReceive('type')->andReturn('thing');
    $purging->shouldReceive('removeSubject')->once()->andReturnUsing(function () use (&$seen, $id): void {
        $seen['open'] = DB::table('interaction_reports')->where('subject_id', $id)->where('state', 'open')->count();
        $seen['closed'] = DB::table('interaction_reports')->where('subject_id', $id)->where('state', 'upheld')->count();
        // What a module's purge does: reports and the counter row go.
        DB::table('interaction_reports')->where('subject_id', $id)->delete();
        DB::table('interaction_subject_counters')->where('subject_id', $id)->delete();
    });
    $registry = new SubjectTypeRegistry;
    $registry->register($purging);
    app()->instance(SubjectTypeRegistry::class, $registry);
    app()->forgetInstance(Subjects::class);

    $closed = app(ResolveReport::class)->handle((string) $brand->getKey(), 'fixture', 'thing', $id, ReportState::Upheld, ReportResolution::SubjectRemoved, (string) Str::ulid());

    expect($closed['closed'])->toBe(1)
        ->and($seen)->toBe(['open' => 0, 'closed' => 1])
        ->and(DB::table('interaction_subject_counters')->where('subject_id', $id)->count())->toBe(0);
});

it('refuses a resolution that does not fit the target', function (): void {
    $brand = $this->withBrand();

    expect(fn () => app(ResolveReport::class)->handle((string) $brand->getKey(), 'platform', 'comment', (string) Str::ulid(), ReportState::Upheld, ReportResolution::SubjectRemoved, 'm'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(ResolveReport::class)->handle((string) $brand->getKey(), 'fixture', 'thing', (string) Str::ulid(), ReportState::Dismissed, ReportResolution::Hidden, 'm'))
        ->toThrow(InvalidArgumentException::class);
});
