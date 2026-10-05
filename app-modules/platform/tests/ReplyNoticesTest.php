<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\HideComment;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Interactions\ReplyNotices;
use Konventix\Platform\Interactions\Subject;
use Konventix\Platform\Interactions\SubjectTypeRegistry;
use Konventix\Platform\Models\Brand;

/**
 * #413: the read contract Messaging asks — who is told about a reply, and
 * what the notice may say — answered from Platform's own tables and the
 * subject's own visibility rule. Null is "tell nobody".
 */
function replyScene(Brand $brand, string $body = 'A reply'): array
{
    $id = (string) Str::ulid();
    $subject = interactionsSubject($id);
    $rootAuthor = User::factory()->create();
    $replier = User::factory()->create();
    $root = app(PostComment::class)->handle($subject, $rootAuthor, 'The root');
    $reply = app(PostComment::class)->handle($subject, $replier, $body, $root);

    return [$brand, $subject, $root, $reply, $rootAuthor, $replier, $id];
}

it('names the root comment\'s author, the replier, the subject and a link to the reply', function (): void {
    [$brand, , , $reply, $rootAuthor, $replier, $id] = replyScene($this->withBrand());

    $notice = app(ReplyNotices::class)->forComment($reply->id);

    expect($notice)->not->toBeNull()
        ->and($notice->recipientUserId)->toBe((string) $rootAuthor->getKey())
        ->and($notice->replierUserId)->toBe((string) $replier->getKey())
        ->and($notice->brandId)->toBe((string) $brand->getKey())
        ->and($notice->subjectLabel)->toBe('Thing '.$id)
        ->and($notice->url)->toBe('/things/'.$id.'#comment-'.$reply->id)
        ->and($notice->excerpt)->toBe('A reply');
});

it('cuts the excerpt at 200 characters', function (): void {
    [, , , $reply] = replyScene($this->withBrand(), str_repeat('a', 300));

    expect(mb_strlen(app(ReplyNotices::class)->forComment($reply->id)->excerpt))->toBeLessThanOrEqual(200);
});

it('tells nobody about a top-level comment, a reply to oneself, or a reply nobody can see yet', function (): void {
    [, $subject, $root, $reply, $rootAuthor] = replyScene($this->withBrand());
    $notices = app(ReplyNotices::class);

    expect($notices->forComment($root->id))->toBeNull();

    $own = app(PostComment::class)->handle($subject, $rootAuthor, 'Replying to myself', $root);
    expect($notices->forComment($own->id))->toBeNull();

    $reply->forceFill(['state' => 'pending'])->save();
    expect($notices->forComment($reply->id))->toBeNull();
});

it('tells nobody when the root is hidden, removed or its author erased', function (): void {
    [, , $root, $reply] = replyScene($this->withBrand());
    $notices = app(ReplyNotices::class);

    app(HideComment::class)->handle($root, (string) User::factory()->create()->getKey());
    expect($notices->forComment($reply->id))->toBeNull();

    $root->forceFill(['state' => 'visible', 'author_user_id' => null])->save();
    expect($notices->forComment($reply->id))->toBeNull();
});

it('tells nobody when the recipient may no longer see the subject', function (): void {
    $brand = $this->withBrand();
    $id = (string) Str::ulid();
    $type = interactionsFakeSubjectType([], [$id], type: 'invisible-'.Str::lower(Str::random(6)));
    app(SubjectTypeRegistry::class)->register($type);
    // Writable but not viewable: posting works, `canView` refuses at send time.
    $subject = new Subject($type, $id, (string) $brand->getKey());
    $root = app(PostComment::class)->handle($subject, User::factory()->create(), 'Root');
    $reply = app(PostComment::class)->handle($subject, User::factory()->create(), 'Reply', $root);

    expect(app(ReplyNotices::class)->forComment($reply->id))->toBeNull();
});
