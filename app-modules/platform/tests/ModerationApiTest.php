<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Actions\Interactions\ReportComment;
use Konventix\Platform\Actions\Interactions\ReportSubject;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Interactions\ResetsSubjectFields;
use Konventix\Platform\Interactions\Subject;
use Konventix\Platform\Interactions\SubjectDescription;
use Konventix\Platform\Interactions\SubjectType;
use Konventix\Platform\Interactions\SubjectTypeRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Models\Operator;

/**
 * The moderation queue and comment decisions through the token API (#741):
 * the console's Query, queue and Actions; the token, not a person, is named
 * in the audit trail. Helper names are prefixed `modApi`.
 */

/** A subject type that can be removed and reset, and remembers who was named as the moderator. */
final class ModApiResettableType implements ResetsSubjectFields, SubjectType
{
    /** @var list<array{0: string, 1: ?string}> */
    public array $removed = [];

    /** @var list<array{0: string, 1: ?string}> */
    public array $resets = [];

    public function module(): string
    {
        return 'fixture';
    }

    public function type(): string
    {
        return 'profile-like';
    }

    public function exists(string $id): bool
    {
        return true;
    }

    public function canView(?Authenticatable $user, string $id): bool
    {
        return true;
    }

    public function canInteract(Authenticatable $user, string $id): bool
    {
        return true;
    }

    public function commentMode(string $id): CommentMode
    {
        return CommentMode::Off;
    }

    public function describe(string $id): SubjectDescription
    {
        return new SubjectDescription('Thing '.$id, null, removable: true, resettable: ['tagline' => 'Tagline']);
    }

    public function removeSubject(string $id, string $reason, ?string $moderatorUserId): void
    {
        $this->removed[] = [$id, $moderatorUserId];
    }

    public function resetSubjectFields(string $id, array $fields, string $reason, ?string $moderatorUserId, string $brandId): array
    {
        $this->resets[] = [$id, $moderatorUserId];

        return [];
    }
}

/** The resettable type, registered. */
function modApiType(): ModApiResettableType
{
    app(SubjectTypeRegistry::class)->register($type = new ModApiResettableType);

    return $type;
}

/** A reported subject of the resettable type on `$brand`; returns its id. */
function modApiReportedSubject(ModApiResettableType $type, Brand $brand): string
{
    $id = (string) Str::ulid();
    app(ReportSubject::class)->handle(new Subject($type, $id, (string) $brand->getKey()), User::factory()->create(), ReportReason::Abuse, null);

    return $id;
}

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

it('runs a dry run of each comment decision, refuses what the real call refuses, and changes nothing', function (): void {
    ['secret' => $secret] = modApiWorld();
    $headers = apiHeaders($secret);
    $comment = app(PostComment::class)->handle(interactionsSubject((string) Str::ulid(), CommentMode::Premoderated), User::factory()->create(), 'Waiting');

    $this->postJson(apiUrl("brands/sxlan/moderation/comments/{$comment->id}:approve?dryRun=true"), [], $headers)
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.state', 'visible');
    $this->postJson(apiUrl("brands/sxlan/moderation/comments/{$comment->id}:hide?dryRun=true"), [], $headers)->assertOk()->assertJsonPath('data.state', 'hidden');
    $this->postJson(apiUrl("brands/sxlan/moderation/comments/{$comment->id}:remove?dryRun=true"), [], $headers)->assertOk()->assertJsonPath('data.state', 'removed');

    expect(InteractionComment::withoutBrandScope()->whereKey($comment->id)->value('state'))->toBe(CommentState::Pending)
        ->and(DB::table('audit_log_entries')->where('action', 'platform.interactions.comment-moderated')->count())->toBe(0);

    // A removed comment is refused in a dry run as it is for real.
    $this->postJson(apiUrl("brands/sxlan/moderation/comments/{$comment->id}:remove"), [], $headers)->assertOk();
    $this->postJson(apiUrl("brands/sxlan/moderation/comments/{$comment->id}:approve?dryRun=true"), [], $headers)->assertStatus(409);
});

it('refuses a dry run of a comment decision without the capability', function (): void {
    ['secret' => $secret] = modApiWorld(['platform.view-media']);
    $comment = app(PostComment::class)->handle(interactionsSubject((string) Str::ulid(), CommentMode::Premoderated), User::factory()->create(), 'Waiting');

    $this->postJson(apiUrl("brands/sxlan/moderation/comments/{$comment->id}:approve?dryRun=true"), [], apiHeaders($secret))->assertForbidden();
});

it('closes the reports on a comment in each resolution, audited with the token and no person', function (): void {
    ['secret' => $secret, 'token' => $token] = modApiWorld();
    $headers = apiHeaders($secret);
    $subject = interactionsSubject((string) Str::ulid());
    $hidden = app(PostComment::class)->handle($subject, User::factory()->create(), 'Rude');
    $removed = app(PostComment::class)->handle($subject, User::factory()->create(), 'Ruder');
    $fine = app(PostComment::class)->handle($subject, User::factory()->create(), 'Fine');

    foreach ([$hidden, $removed, $fine] as $comment) {
        app(ReportComment::class)->handle($comment, $subject, User::factory()->create(), ReportReason::Abuse, null);
        app(ReportComment::class)->handle($comment, $subject, User::factory()->create(), ReportReason::Spam, null);
    }

    $this->postJson(apiUrl("brands/sxlan/moderation/targets/platform/comment/{$hidden->id}:resolve"), ['decision' => 'upheld', 'resolution' => 'hidden', 'reason' => 'Rude'], $headers)
        ->assertOk()->assertJsonPath('data.closed', 2)->assertJsonPath('data.skippedFields', []);
    $this->postJson(apiUrl("brands/sxlan/moderation/targets/platform/comment/{$removed->id}:resolve"), ['decision' => 'upheld', 'resolution' => 'removed'], $headers)->assertOk()->assertJsonPath('data.closed', 2);
    $this->postJson(apiUrl("brands/sxlan/moderation/targets/platform/comment/{$fine->id}:resolve"), ['decision' => 'dismissed', 'resolution' => 'none'], $headers)->assertOk()->assertJsonPath('data.closed', 2);

    $state = fn (InteractionComment $c) => InteractionComment::withoutBrandScope()->whereKey($c->id)->value('state');
    expect($state($hidden))->toBe(CommentState::Hidden)
        ->and($state($removed))->toBe(CommentState::Removed)
        ->and($state($fine))->toBe(CommentState::Visible)
        ->and(DB::table('interaction_reports')->where('state', 'open')->count())->toBe(0)
        ->and(DB::table('interaction_reports')->whereNotNull('resolved_by_user_id')->count())->toBe(0);

    $entries = DB::table('audit_log_entries')->where('action', 'platform.interactions.report-resolved')->get();
    expect($entries)->toHaveCount(3)
        ->and($entries->pluck('actor_type')->unique()->all())->toBe(['api_token'])
        ->and($entries->pluck('actor_id')->unique()->all())->toBe([(string) $token->getKey()])
        ->and($entries->pluck('actor_user_id')->filter()->all())->toBe([]);
});

it('removes a subject and resets profile fields on a report with no moderator named, the token audited', function (): void {
    ['secret' => $secret, 'brand' => $brand, 'token' => $token] = modApiWorld();
    $headers = apiHeaders($secret);
    $type = modApiType();
    $gone = modApiReportedSubject($type, $brand);
    $reset = modApiReportedSubject($type, $brand);
    $kept = modApiReportedSubject($type, $brand);

    $this->postJson(apiUrl("brands/sxlan/moderation/targets/fixture/profile-like/{$gone}:resolve"), ['decision' => 'upheld', 'resolution' => 'subject_removed', 'reason' => 'Illegal'], $headers)->assertOk()->assertJsonPath('data.closed', 1);
    $this->postJson(apiUrl("brands/sxlan/moderation/targets/fixture/profile-like/{$reset}:resolve"), ['decision' => 'upheld', 'resolution' => 'fields_reset', 'fields' => ['tagline']], $headers)->assertOk();
    $this->postJson(apiUrl("brands/sxlan/moderation/targets/fixture/profile-like/{$kept}:resolve"), ['decision' => 'upheld', 'resolution' => 'none'], $headers)->assertOk();

    expect($type->removed)->toBe([[$gone, null]])
        ->and($type->resets)->toBe([[$reset, null]])
        ->and(DB::table('audit_log_entries')->where('action', 'platform.interactions.report-resolved')->where('actor_id', (string) $token->getKey())->count())->toBe(3);
});

it('refuses a resolution that does not fit, a blank reason and an unknown field, and closes nothing', function (): void {
    ['secret' => $secret, 'brand' => $brand] = modApiWorld();
    $headers = apiHeaders($secret);
    $type = modApiType();
    $id = modApiReportedSubject($type, $brand);
    $path = "brands/sxlan/moderation/targets/fixture/profile-like/{$id}:resolve";

    $this->postJson(apiUrl($path), ['decision' => 'dismissed', 'resolution' => 'subject_removed'], $headers)->assertStatus(422)->assertJsonValidationErrors('resolution');
    $this->postJson(apiUrl($path), ['decision' => 'upheld', 'resolution' => 'hidden'], $headers)->assertStatus(422)->assertJsonValidationErrors('resolution');
    $this->postJson(apiUrl($path), ['decision' => 'upheld', 'resolution' => 'fields_reset', 'fields' => ['nope']], $headers)->assertStatus(422)->assertJsonValidationErrors('resolution');
    $this->postJson(apiUrl($path), ['decision' => 'upheld', 'resolution' => 'none', 'reason' => '   '], $headers)->assertStatus(422)->assertJsonValidationErrors('reason');
    $this->postJson(apiUrl($path), ['decision' => 'maybe', 'resolution' => 'none'], $headers)->assertStatus(422)->assertJsonValidationErrors('decision');

    expect(DB::table('interaction_reports')->where('state', 'open')->count())->toBe(1)->and($type->removed)->toBe([]);
});

it('answers 404 for another brand\'s report and for one already closed', function (): void {
    ['secret' => $secret, 'brand' => $brand] = modApiWorld();
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'other']);
    $type = modApiType();
    $foreign = modApiReportedSubject($type, $other);
    $own = modApiReportedSubject($type, $brand);
    $headers = apiHeaders($secret);
    $body = ['decision' => 'upheld', 'resolution' => 'subject_removed'];

    // The report is filed on another brand: not there for this brand's route.
    $this->postJson(apiUrl("brands/sxlan/moderation/targets/fixture/profile-like/{$foreign}:resolve"), $body, $headers)->assertNotFound();
    $this->postJson(apiUrl("brands/sxlan/moderation/targets/fixture/profile-like/{$own}:resolve"), $body, $headers)->assertOk();
    $this->postJson(apiUrl("brands/sxlan/moderation/targets/fixture/profile-like/{$own}:resolve"), $body, $headers)->assertNotFound();

    expect($type->removed)->toBe([[$own, null]])
        ->and(DB::table('interaction_reports')->where('subject_id', $foreign)->value('state'))->toBe('open');
});

it('refuses closing reports, dry run or not, to a token without the capability', function (): void {
    ['secret' => $secret, 'brand' => $brand] = modApiWorld(['platform.view-media']);
    $id = modApiReportedSubject(modApiType(), $brand);

    foreach (['', '?dryRun=true'] as $suffix) {
        $this->postJson(apiUrl("brands/sxlan/moderation/targets/fixture/profile-like/{$id}:resolve{$suffix}"), ['decision' => 'upheld', 'resolution' => 'none'], apiHeaders($secret))->assertForbidden();
    }

    expect(DB::table('interaction_reports')->where('state', 'open')->count())->toBe(1);
});

it('runs a dry run of closing reports: the answer is the real one and the reports stay open', function (): void {
    ['secret' => $secret, 'brand' => $brand] = modApiWorld();
    $headers = apiHeaders($secret);
    $subject = interactionsSubject((string) Str::ulid());
    $comment = app(PostComment::class)->handle($subject, User::factory()->create(), 'Rude');
    app(ReportComment::class)->handle($comment, $subject, User::factory()->create(), ReportReason::Abuse, null);

    $this->postJson(apiUrl("brands/sxlan/moderation/targets/platform/comment/{$comment->id}:resolve?dryRun=true"), ['decision' => 'upheld', 'resolution' => 'removed'], $headers)
        ->assertOk()->assertHeader('Konventix-Dry-Run', 'true')->assertJsonPath('data.closed', 1);
    $this->postJson(apiUrl("brands/sxlan/moderation/targets/platform/comment/{$comment->id}:resolve?dryRun=true"), ['decision' => 'dismissed', 'resolution' => 'hidden'], $headers)->assertStatus(422);

    expect(DB::table('interaction_reports')->where('state', 'open')->count())->toBe(1)
        ->and(InteractionComment::withoutBrandScope()->whereKey($comment->id)->value('state'))->toBe(CommentState::Visible)
        ->and(DB::table('audit_log_entries')->where('action', 'platform.interactions.report-resolved')->count())->toBe(0);
});
