<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Interactions\SubjectTypeRegistry;
use Konventix\Platform\Models\Brand;

beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->id = (string) Str::ulid();
    $this->readOnly = (string) Str::ulid();
    app(SubjectTypeRegistry::class)->register(interactionsFakeSubjectType([$this->id, $this->readOnly], [$this->id], type: 'endpoint'));
    $this->base = "/interactions/fixture/endpoint/{$this->id}";
});

it('lets a guest read and refuses every guest write with 401', function (): void {
    $this->getJson("{$this->base}/comments")->assertOk()->assertJsonPath('canComment', false)->assertJsonPath('signedIn', false);
    $this->postJson("{$this->base}/comments", ['body' => 'Hi'])->assertUnauthorized();
    $this->postJson("{$this->base}/reaction")->assertUnauthorized();
    $this->postJson("{$this->base}/reports", ['reason' => 'spam'])->assertUnauthorized();
});

it('posts, pages and names the author by handle only', function (): void {
    $author = User::factory()->create(['username' => 'pixelpaula']);

    $this->actingAs($author)->postJson("{$this->base}/comments", ['body' => 'Look at https://example.org/a.'])
        ->assertCreated()
        ->assertJsonPath('authorHandle', 'pixelpaula')
        ->assertJsonPath('isMine', true)
        ->assertJsonMissingPath('authorUserId');

    $page = $this->getJson("{$this->base}/comments")->assertOk()->json();

    expect($page['total'])->toBe(1)
        ->and($page['comments'][0]['body'])->toBe('Look at https://example.org/a.')
        ->and(json_encode($page))->not->toContain((string) $author->getKey());
});

it('pages thread roots by cursor with their replies attached', function (): void {
    $subject = app(Subjects::class)->resolve('fixture', 'endpoint', $this->id, null);
    $post = app(PostComment::class);
    $roots = collect(range(1, 21))->map(fn (int $n) => $post->handle($subject, User::factory()->create(), "Root {$n}"));
    $post->handle($subject, User::factory()->create(), 'Reply', $roots[0]);

    $first = $this->getJson("{$this->base}/comments")->json();
    $second = $this->getJson("{$this->base}/comments?cursor={$first['nextCursor']}")->json();

    expect(collect($first['comments'])->whereNull('parentId'))->toHaveCount(20)
        ->and(collect($first['comments'])->where('parentId', $roots[0]->id)->pluck('body')->all())->toBe(['Reply'])
        ->and(collect($second['comments'])->pluck('body')->all())->toBe(['Root 21'])
        ->and($second['nextCursor'])->toBeNull();
});

it('answers a guest\'s forged cursor with the first page instead of an error', function (): void {
    $subject = app(Subjects::class)->resolve('fixture', 'endpoint', $this->id, null);
    app(PostComment::class)->handle($subject, User::factory()->create(), 'First');
    $forged = [
        base64_encode((string) json_encode(['nope' => 1, '_pointsToNextItems' => true])),
        base64_encode((string) json_encode(['created_at' => 'not a date', 'id' => (string) Str::ulid(), '_pointsToNextItems' => true])),
        base64_encode((string) json_encode(['created_at' => '2026-10-02 10:00:00', 'id' => "x'; drop", '_pointsToNextItems' => true])),
        base64_encode((string) json_encode(['created_at' => ['a'], 'id' => (string) Str::ulid(), '_pointsToNextItems' => true])),
        'not-base64-at-all',
    ];

    foreach ($forged as $cursor) {
        $this->getJson("{$this->base}/comments?cursor=".rawurlencode($cursor))->assertOk()->assertJsonPath('comments.0.body', 'First');
    }
});

it('answers 404 for a subject the viewer may not see and 422 on the body for one they may only read', function (): void {
    $viewer = User::factory()->create();
    $hidden = (string) Str::ulid();

    $this->actingAs($viewer)->postJson("/interactions/fixture/endpoint/{$hidden}/comments", ['body' => 'x'])->assertNotFound();
    $this->actingAs($viewer)->postJson("/interactions/nobody/endpoint/{$this->id}/reaction")->assertNotFound();
    $this->actingAs($viewer)->postJson("/interactions/fixture/endpoint/{$this->readOnly}/comments", ['body' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('body');
});

it('answers 404 for another brand\'s comment on this brand\'s host', function (): void {
    $other = Brand::factory()->create(['operator_id' => $this->brand->operator_id, 'slug' => 'int-endpoints-other']);
    $this->withBrand($other);
    $subject = app(Subjects::class)->resolve('fixture', 'endpoint', $this->id, null);
    $foreign = app(PostComment::class)->handle($subject, User::factory()->create(), 'Elsewhere');
    $this->withBrand($this->brand);

    $this->actingAs(User::factory()->create())->postJson("/interactions/comments/{$foreign->id}/reaction")->assertNotFound();
    $this->actingAs(User::factory()->create())->postJson("/interactions/comments/{$foreign->id}/reports", ['reason' => 'spam'])->assertNotFound();
});

it('likes and unlikes with the count in the answer', function (): void {
    $fan = User::factory()->create();

    $this->actingAs($fan)->postJson("{$this->base}/reaction")->assertOk()->assertExactJson(['count' => 1, 'reacted' => true]);
    $this->actingAs($fan)->postJson("{$this->base}/reaction")->assertOk()->assertExactJson(['count' => 1, 'reacted' => true]);
    $this->actingAs($fan)->deleteJson("{$this->base}/reaction")->assertOk()->assertExactJson(['count' => 0, 'reacted' => false]);
});

it('refuses a second report with a message on the reason field and validates the reason', function (): void {
    $reporter = User::factory()->create();

    $this->actingAs($reporter)->postJson("{$this->base}/reports", ['reason' => 'nonsense'])->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->actingAs($reporter)->postJson("{$this->base}/reports", ['reason' => 'abuse', 'note' => 'Rude'])->assertNoContent();
    $this->actingAs($reporter)->postJson("{$this->base}/reports", ['reason' => 'abuse'])->assertUnprocessable()->assertJsonValidationErrors('reason');
});

it('throttles comments at ten a minute per person', function (): void {
    $chatty = User::factory()->create();

    foreach (range(1, 10) as $n) {
        $this->actingAs($chatty)->postJson("{$this->base}/comments", ['body' => "Comment {$n}"])->assertCreated();
    }

    $this->actingAs($chatty)->postJson("{$this->base}/comments", ['body' => 'One too many'])->assertTooManyRequests();
});

it('replies, likes a comment, refuses liking one\'s own and deletes only what is allowed', function (): void {
    $author = User::factory()->create();
    $other = User::factory()->create();
    $subject = app(Subjects::class)->resolve('fixture', 'endpoint', $this->id, null);
    $root = app(PostComment::class)->handle($subject, $author, 'Root');

    $this->actingAs($other)->postJson("/interactions/comments/{$root->id}/replies", ['body' => 'Reply'])->assertCreated()->assertJsonPath('parentId', $root->id);
    $this->actingAs($other)->postJson("/interactions/comments/{$root->id}/reaction")->assertOk()->assertExactJson(['count' => 1, 'reacted' => true]);
    $this->actingAs($author)->postJson("/interactions/comments/{$root->id}/reaction")->assertUnprocessable()->assertJsonValidationErrors('comment');
    $this->actingAs($other)->deleteJson("/interactions/comments/{$root->id}")->assertForbidden();
    $this->actingAs($author)->deleteJson("/interactions/comments/{$root->id}")->assertNoContent();
});
