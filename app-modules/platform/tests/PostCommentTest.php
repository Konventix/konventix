<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\DeleteOwnComment;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Events\CommentPosted;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Models\InteractionComment;

it('posts a visible comment, counts it and announces it after commit', function (): void {
    $this->withBrand();
    Event::fake([CommentPosted::class]);
    $subject = interactionsSubject((string) Str::ulid());
    $author = User::factory()->create();

    $comment = app(PostComment::class)->handle($subject, $author, '  Great shot!  ');

    expect($comment->body)->toBe('Great shot!')
        ->and($comment->state)->toBe(CommentState::Visible)
        ->and(DB::table('interaction_subject_counters')->where('subject_id', $subject->id)->value('comment_count'))->toBe(1);
    Event::assertDispatched(CommentPosted::class, fn (CommentPosted $event): bool => $event->commentId === $comment->id && $event->state === 'visible');
});

it('holds a comment for approval on a premoderated subject and does not count it', function (): void {
    $this->withBrand();
    $subject = interactionsSubject((string) Str::ulid(), CommentMode::Premoderated);

    $comment = app(PostComment::class)->handle($subject, User::factory()->create(), 'Wait for me');

    expect($comment->state)->toBe(CommentState::Pending)
        ->and(DB::table('interaction_subject_counters')->where('subject_id', $subject->id)->value('comment_count'))->toBe(0);
});

it('refuses an empty body, a body over 2000 characters and a subject with comments off', function (): void {
    $this->withBrand();
    $author = User::factory()->create();
    $open = interactionsSubject((string) Str::ulid());

    expect(fn () => app(PostComment::class)->handle($open, $author, '   '))->toThrow(InteractionRefused::class)
        ->and(fn () => app(PostComment::class)->handle($open, $author, str_repeat('a', 2001)))->toThrow(InteractionRefused::class)
        ->and(app(PostComment::class)->handle($open, $author, str_repeat('a', 2000))->body)->toHaveLength(2000);

    $closed = interactionsSubject((string) Str::ulid(), CommentMode::Off);

    expect(fn () => app(PostComment::class)->handle($closed, $author, 'Hello'))->toThrow(InteractionRefused::class);
});

it('folds a reply to a reply onto the thread root', function (): void {
    $this->withBrand();
    $subject = interactionsSubject((string) Str::ulid());
    $post = app(PostComment::class);
    $root = $post->handle($subject, User::factory()->create(), 'Root');
    $reply = $post->handle($subject, User::factory()->create(), 'Reply', $root);
    $deeper = $post->handle($subject, User::factory()->create(), 'Reply to reply', $reply);

    expect($reply->parent_id)->toBe($root->id)
        ->and($deeper->parent_id)->toBe($root->id);
});

it('lets the author delete their comment and keeps a root with replies as removed', function (): void {
    $this->withBrand();
    $subject = interactionsSubject((string) Str::ulid());
    $author = User::factory()->create();
    $post = app(PostComment::class);
    $lonely = $post->handle($subject, $author, 'Alone');
    $root = $post->handle($subject, $author, 'Root');
    $post->handle($subject, User::factory()->create(), 'Reply', $root);

    app(DeleteOwnComment::class)->handle($lonely, $subject, $author);
    app(DeleteOwnComment::class)->handle($root->refresh(), $subject, $author);

    expect(InteractionComment::query()->find($lonely->id))->toBeNull()
        ->and($root->refresh()->state)->toBe(CommentState::Removed)
        ->and(fn () => app(DeleteOwnComment::class)->handle($root, $subject, User::factory()->create()))->toThrow(InteractionRefused::class);
});
