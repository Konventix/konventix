<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Actions\Interactions\ReportComment;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Models\Operator;

/**
 * The moderation queue and comment decisions through the token API (#741):
 * the console's Query, queue and Actions; the token, not a person, is named
 * in the audit trail. Helper names are prefixed `modApi`.
 */

/** @return array{secret: string, brand: Brand, token: ApiToken} */
function modApiWorld(array $permissions = ['platform.moderate-interactions']): array
{
    [$operator, $token, $secret] = apiTokenFor($permissions);
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);
    app(BrandContext::class)->set($brand);

    return ['secret' => $secret, 'brand' => $brand, 'token' => $token];
}

it('lists reported targets and pending comments of a brand, records the personal-data read, and shows no other brand\'s', function (): void {
    ['secret' => $secret, 'brand' => $brand] = modApiWorld();
    $headers = apiHeaders($secret);
    $subject = interactionsSubject((string) Str::ulid());
    $comment = app(PostComment::class)->handle($subject, User::factory()->create(), 'Rude');
    app(ReportComment::class)->handle($comment, $subject, User::factory()->create(), ReportReason::Abuse, null);
    app(ReportComment::class)->handle($comment, $subject, User::factory()->create(), ReportReason::Spam, null);
    $pending = interactionsSubject((string) Str::ulid(), CommentMode::Premoderated);
    app(PostComment::class)->handle($pending, User::factory()->create(), 'Waiting');

    $this->getJson(apiUrl('brands/sxlan/moderation'), $headers)->assertOk()
        ->assertJsonPath('meta.count', 1)
        ->assertJsonPath('data.0.kind', 'report')
        ->assertJsonPath('data.0.reportCount', 2)
        ->assertJsonPath('data.0.reasons', ['abuse', 'spam'])
        ->assertJsonPath('data.0.commentId', $comment->id);
    $this->getJson(apiUrl('brands/sxlan/moderation?kind=pending'), $headers)->assertOk()
        ->assertJsonPath('data.0.excerpt', 'Waiting')->assertJsonPath('data.0.commentState', 'pending');
    $this->getJson(apiUrl('brands/sxlan/moderation?kind=bogus'), $headers)->assertStatus(422);

    expect(DB::table('audit_log_entries')->where('action', 'extensibility.api.personal-data-read')->count())->toBe(2);
});

it('approves, hides and removes a comment, audited with the token named and no person', function (): void {
    ['secret' => $secret, 'token' => $token] = modApiWorld();
    $headers = apiHeaders($secret);
    $subject = interactionsSubject((string) Str::ulid(), CommentMode::Premoderated);
    $comment = app(PostComment::class)->handle($subject, User::factory()->create(), 'Waiting');

    $this->postJson(apiUrl("brands/sxlan/moderation/comments/{$comment->id}:approve"), [], $headers)->assertOk()->assertJsonPath('data.state', 'visible');
    $this->postJson(apiUrl("brands/sxlan/moderation/comments/{$comment->id}:hide"), [], $headers)->assertOk()->assertJsonPath('data.state', 'hidden');
    $this->postJson(apiUrl("brands/sxlan/moderation/comments/{$comment->id}:remove"), [], $headers)->assertOk()->assertJsonPath('data.state', 'removed');
    // A removed comment cannot be approved again.
    $this->postJson(apiUrl("brands/sxlan/moderation/comments/{$comment->id}:approve"), [], $headers)->assertStatus(409);

    $entries = DB::table('audit_log_entries')->where('action', 'platform.interactions.comment-moderated')->orderBy('id')->get();
    expect($entries)->toHaveCount(3)
        ->and($entries->pluck('actor_type')->unique()->all())->toBe(['api_token'])
        ->and($entries[0]->actor_id)->toBe((string) $token->getKey())
        ->and(InteractionComment::withoutBrandScope()->whereKey($comment->id)->value('moderated_by_user_id'))->toBeNull();
});

it('answers 404 for another brand\'s comment and another operator\'s brand', function (): void {
    ['secret' => $secret, 'brand' => $brand] = modApiWorld();
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    app(BrandContext::class)->set($other);
    $foreign = app(PostComment::class)->handle(interactionsSubject((string) Str::ulid()), User::factory()->create(), 'Theirs');
    Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey(), 'slug' => 'foreign']);
    $headers = apiHeaders($secret);

    $this->postJson(apiUrl("brands/sxlan/moderation/comments/{$foreign->id}:remove"), [], $headers)->assertNotFound();
    $this->getJson(apiUrl('brands/foreign/moderation'), $headers)->assertNotFound();

    expect($foreign->fresh()->state->value)->toBe('visible');
});

it('refuses the queue and each decision to a token without the capability', function (): void {
    ['secret' => $secret] = modApiWorld(['platform.view-brands']);
    $comment = app(PostComment::class)->handle(interactionsSubject((string) Str::ulid()), User::factory()->create(), 'Hi');
    $headers = apiHeaders($secret);

    $this->getJson(apiUrl('brands/sxlan/moderation'), $headers)->assertForbidden();
    $this->postJson(apiUrl("brands/sxlan/moderation/comments/{$comment->id}:hide"), [], $headers)->assertForbidden();

    expect($comment->fresh()->state->value)->toBe('visible');
});
