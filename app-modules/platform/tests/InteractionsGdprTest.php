<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Actions\Interactions\ReactToComment;
use Konventix\Platform\Actions\Interactions\ReactToSubject;
use Konventix\Platform\Actions\Interactions\ReportSubject;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Gdpr\HubAccessGdprHandler;
use Konventix\Platform\Interactions\SubjectPurger;
use Konventix\Platform\Models\InteractionComment;

it('exports a person\'s comments, likes and reports', function (): void {
    $this->withBrand();
    $subject = interactionsSubject((string) Str::ulid());
    $person = User::factory()->create();
    app(PostComment::class)->handle($subject, $person, 'Mine');
    app(ReactToSubject::class)->handle($subject, $person);
    app(ReportSubject::class)->handle($subject, $person, ReportReason::Other, 'Note');

    $export = (new HubAccessGdprHandler)->exportFor(SubjectRef::forUser((string) $person->getKey()))['interactions'];

    expect($export['comments'][0]['body'])->toBe('Mine')
        ->and($export['reactions'])->toHaveCount(1)
        ->and($export['reports'][0]['note'])->toBe('Note');
});

it('keeps comment text without an author and drops likes and reports with their counts', function (): void {
    $this->withBrand();
    $subject = interactionsSubject((string) Str::ulid());
    $person = User::factory()->create();
    $comment = app(PostComment::class)->handle($subject, $person, 'Stays');
    app(ReactToSubject::class)->handle($subject, $person);
    app(ReportSubject::class)->handle($subject, $person, ReportReason::Spam, null);

    (new HubAccessGdprHandler)->delete(SubjectRef::forUser((string) $person->getKey()), DeletionMode::Anonymize);

    expect($comment->refresh()->author_user_id)->toBeNull()
        ->and($comment->body)->toBe('Stays')
        ->and(DB::table('interaction_reactions')->count())->toBe(0)
        ->and(DB::table('interaction_reports')->count())->toBe(0)
        ->and((array) DB::table('interaction_subject_counters')->where('subject_id', $subject->id)->first(['reaction_count', 'open_report_count']))
        ->toBe(['reaction_count' => 0, 'open_report_count' => 0]);
});

it('purges everything on a subject and nothing elsewhere', function (): void {
    $this->withBrand();
    $gone = interactionsSubject((string) Str::ulid());
    $kept = interactionsSubject((string) Str::ulid());
    $comment = app(PostComment::class)->handle($gone, User::factory()->create(), 'Bye');
    app(ReactToComment::class)->handle($comment, $gone, User::factory()->create());
    app(PostComment::class)->handle($kept, User::factory()->create(), 'Stay');

    app(SubjectPurger::class)->purge($gone->module(), $gone->typeKey(), [$gone->id]);

    expect(InteractionComment::query()->pluck('body')->all())->toBe(['Stay'])
        ->and(DB::table('interaction_reactions')->count())->toBe(0)
        ->and(DB::table('interaction_subject_counters')->where('subject_id', $gone->id)->exists())->toBeFalse();
});

it('nulls an erased moderator in the moderation columns of other people\'s rows', function (): void {
    $this->withBrand();
    $subject = interactionsSubject((string) Str::ulid());
    $author = User::factory()->create();
    $reporter = User::factory()->create();
    $moderator = User::factory()->create();
    $comment = app(PostComment::class)->handle($subject, $author, 'Moderated');
    app(ReportSubject::class)->handle($subject, $reporter, ReportReason::Spam, null);
    DB::table('interaction_comments')->where('id', $comment->id)->update(['moderated_by_user_id' => $moderator->getKey()]);
    DB::table('interaction_reports')->update(['state' => 'dismissed', 'resolution' => 'none', 'resolved_by_user_id' => $moderator->getKey(), 'resolved_at' => now()]);

    (new HubAccessGdprHandler)->delete(SubjectRef::forUser((string) $moderator->getKey()), DeletionMode::Anonymize);

    expect($comment->refresh()->moderated_by_user_id)->toBeNull()
        ->and($comment->author_user_id)->toBe($author->getKey())
        ->and(DB::table('interaction_reports')->sole())->resolved_by_user_id->toBeNull()->reporter_user_id->toBe($reporter->getKey())->state->toBe('dismissed');
});
