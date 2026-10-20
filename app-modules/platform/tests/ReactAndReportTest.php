<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Actions\Interactions\ReactToComment;
use Konventix\Platform\Actions\Interactions\ReactToSubject;
use Konventix\Platform\Actions\Interactions\ReportSubject;
use Konventix\Platform\Actions\Interactions\UnreactToSubject;
use Konventix\Platform\Enums\InteractionKind;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Events\ReactionChanged;
use Konventix\Platform\Events\ReportFiled;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Interactions\SubjectTypeRegistry;

it('counts one like per person however often they press it', function (): void {
    $this->withBrand();
    Event::fake([ReactionChanged::class]);
    $subject = interactionsSubject((string) Str::ulid());
    $fan = User::factory()->create();

    expect(app(ReactToSubject::class)->handle($subject, $fan))->toBe(1)
        ->and(app(ReactToSubject::class)->handle($subject, $fan))->toBe(1)
        ->and(app(ReactToSubject::class)->handle($subject, User::factory()->create()))->toBe(2)
        ->and(app(UnreactToSubject::class)->handle($subject, $fan))->toBe(1)
        ->and(app(UnreactToSubject::class)->handle($subject, $fan))->toBe(1);
    // One event per actual change: two likes and one unlike.
    Event::assertDispatchedTimes(ReactionChanged::class, 3);
});

it('likes a comment, recounts it, and refuses liking your own', function (): void {
    $this->withBrand();
    $subject = interactionsSubject((string) Str::ulid());
    $author = User::factory()->create();
    $comment = app(PostComment::class)->handle($subject, $author, 'Mine');

    expect(app(ReactToComment::class)->handle($comment, $subject, User::factory()->create()))->toBe(1)
        ->and($comment->refresh()->reaction_count)->toBe(1)
        ->and(fn () => app(ReactToComment::class)->handle($comment, $subject, $author))->toThrow(InteractionRefused::class);
});

it('takes one report per person and target and refuses the second clearly', function (): void {
    $this->withBrand();
    Event::fake([ReportFiled::class]);
    $subject = interactionsSubject((string) Str::ulid());
    $reporter = User::factory()->create();

    app(ReportSubject::class)->handle($subject, $reporter, ReportReason::PersonalRights, '  That is me  ');

    expect(fn () => app(ReportSubject::class)->handle($subject, $reporter, ReportReason::Spam, null))
        ->toThrow(InteractionRefused::class, __('You have already reported this.'))
        ->and(DB::table('interaction_reports')->where('subject_id', $subject->id)->value('note'))->toBe('That is me')
        ->and(DB::table('interaction_subject_counters')->where('subject_id', $subject->id)->value('open_report_count'))->toBe(1);
    Event::assertDispatchedTimes(ReportFiled::class, 1);
});

it('refuses a note over 500 characters and a write the subject type does not allow', function (): void {
    $this->withBrand();
    $id = (string) Str::ulid();
    $subject = interactionsSubject($id);
    $stranger = User::factory()->create();

    expect(fn () => app(ReportSubject::class)->handle($subject, $stranger, ReportReason::Other, str_repeat('n', 501)))->toThrow(InteractionRefused::class);

    app(SubjectTypeRegistry::class)->register(interactionsFakeSubjectType([$id], [$id], allows: [InteractionKind::Report], type: 'report-only'));
    $reportOnly = app(Subjects::class)->resolve('fixture', 'report-only', $id, null);

    expect(fn () => app(ReactToSubject::class)->handle($reportOnly, $stranger))->toThrow(InteractionRefused::class);
});
