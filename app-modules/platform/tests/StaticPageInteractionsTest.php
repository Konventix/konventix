<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Actions\Interactions\RemoveComment;
use Konventix\Platform\Actions\Interactions\ReportComment;
use Konventix\Platform\Actions\Interactions\ResolveReport;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Enums\PageVisibility;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Enums\ReportResolution;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\StaticPage;

/**
 * The gallery's like / report / comment section under a page-builder page
 * (#802, ADR-0076): off by default, a switch per page, the page's own
 * visibility rules for who may read and write, and the guest page cache never
 * holding anything of a signed-in viewer (#764).
 */
function discussionPage(Brand $brand, array $attributes = []): StaticPage
{
    $page = StaticPage::factory()->published()->make(['slug' => 'fun-tournaments', 'comments_enabled' => true, ...$attributes]);
    $page->brand_id = $brand->getKey();
    $page->save();

    return $page;
}

function discussionBase(StaticPage $page): string
{
    return "/interactions/platform/page/{$page->getKey()}";
}

it('shows no interactions block while the switch is off, which is the default', function (): void {
    $page = discussionPage($this->withBrand(), ['comments_enabled' => false]);

    $this->get('/pages/fun-tournaments')->assertOk()
        ->assertInertia(fn (AssertableInertia $inertia) => $inertia->where('interactions', null));
    expect(StaticPage::withoutBrandScope()->whereKey($page->getKey())->value('comments_enabled'))->toBeFalse();

    // And the JSON endpoints agree: nobody comments on a page that did not open its discussion.
    $this->actingAs(User::factory()->create())->postJson(discussionBase($page).'/comments', ['body' => 'Hi'])->assertStatus(422);
});

it('lets a guest read the block and nothing else', function (): void {
    $page = discussionPage($this->withBrand());
    $subject = app(Subjects::class)->resolve('platform', 'page', $page->getKey(), null);
    app(PostComment::class)->handle($subject, User::factory()->create(['username' => 'pixelpaula']), 'Please add a Mario Kart cup');

    $this->get('/pages/fun-tournaments')->assertOk()->assertInertia(fn (AssertableInertia $inertia) => $inertia
        ->where('interactions.module', 'platform')
        ->where('interactions.type', 'page')
        ->where('interactions.id', $page->getKey())
        ->where('interactions.hasReacted', false)
        ->where('interactions.canReact', false)
        ->where('interactions.canReport', false)
        ->where('interactions.comments.canComment', false)
        ->where('interactions.comments.signedIn', false)
        ->where('interactions.comments.comments.0.body', 'Please add a Mario Kart cup')
        ->where('interactions.comments.comments.0.authorHandle', 'pixelpaula')
        ->where('interactions.comments.comments.0.isMine', false)
        ->where('interactions.comments.comments.0.canDelete', false));

    $this->postJson(discussionBase($page).'/comments', ['body' => 'Hi'])->assertUnauthorized();
    $this->postJson(discussionBase($page).'/reaction')->assertUnauthorized();
    $this->postJson(discussionBase($page).'/reports', ['reason' => 'spam'])->assertUnauthorized();
});

it('lets a signed-in visitor like, report and comment', function (): void {
    $page = discussionPage($this->withBrand());
    $visitor = User::factory()->create();
    $base = discussionBase($page);

    $this->actingAs($visitor)->postJson($base.'/comments', ['body' => 'More fun tournaments, please'])->assertCreated()->assertJsonPath('isMine', true);
    $this->actingAs($visitor)->postJson($base.'/reaction')->assertOk()->assertJsonPath('count', 1);
    $this->actingAs($visitor)->postJson($base.'/reports', ['reason' => 'spam'])->assertNoContent();

    $this->actingAs($visitor)->get('/pages/fun-tournaments')->assertOk()->assertInertia(fn (AssertableInertia $inertia) => $inertia
        ->where('interactions.reactionCount', 1)
        ->where('interactions.hasReacted', true)
        ->where('interactions.canReact', true)
        ->where('interactions.canReport', true)
        ->where('interactions.comments.canComment', true)
        ->where('interactions.comments.comments.0.isMine', true));
});

it('refuses an invisible page everywhere: a draft, a members page to a guest, a registrants page to a member', function (): void {
    $draft = discussionPage($this->withBrand(), ['slug' => 'draft', 'published_at' => null]);
    $members = StaticPage::factory()->published()->make(['slug' => 'members', 'comments_enabled' => true, 'visibility' => PageVisibility::Members]);
    $members->brand_id = $draft->brand_id;
    $members->save();
    $registrants = StaticPage::factory()->published()->make(['slug' => 'attendees', 'comments_enabled' => true, 'visibility' => PageVisibility::Registrants]);
    $registrants->brand_id = $draft->brand_id;
    $registrants->save();
    $member = User::factory()->create();

    $this->getJson(discussionBase($draft).'/comments')->assertNotFound();
    $this->getJson(discussionBase($members).'/comments')->assertNotFound();
    $this->get('/pages/members')->assertNotFound();
    $this->actingAs($member)->postJson(discussionBase($draft).'/comments', ['body' => 'Hi'])->assertNotFound();
    $this->actingAs($member)->getJson(discussionBase($members).'/comments')->assertOk();
    // Nothing bound answers "who is a registrant", so a registrants page fails closed.
    $this->actingAs($member)->postJson(discussionBase($registrants).'/comments', ['body' => 'Hi'])->assertNotFound();
});

it('describes the page for the moderation queue and leaves unpublishing to the editors', function (): void {
    $page = discussionPage($this->withBrand());
    $subject = app(Subjects::class)->resolve('platform', 'page', $page->getKey(), null);

    expect($subject->describe()->label)->toBe($page->title)
        ->and($subject->describe()->url)->toBe('/pages/fun-tournaments')
        ->and($subject->describe()->removable)->toBeFalse()
        ->and(fn () => $subject->remove('x', null))->toThrow(LogicException::class);
});

it('lets moderation remove a comment or uphold a report on one', function (): void {
    $page = discussionPage($this->withBrand());
    $subject = app(Subjects::class)->resolve('platform', 'page', $page->getKey(), null);
    $rude = app(PostComment::class)->handle($subject, User::factory()->create(), 'Rude');
    $spam = app(PostComment::class)->handle($subject, User::factory()->create(), 'Spam');
    app(ReportComment::class)->handle($rude, $subject, User::factory()->create(), ReportReason::Abuse, null);

    app(ResolveReport::class)->handle((string) $page->brand_id, 'platform', 'comment', $rude->id, ReportState::Upheld, ReportResolution::Hidden, (string) Str::ulid());
    app(RemoveComment::class)->handle($spam, (string) Str::ulid());

    expect($rude->refresh()->state)->toBe(CommentState::Hidden)
        ->and($spam->refresh()->state)->toBe(CommentState::Removed)
        ->and(DB::table('interaction_subject_counters')->where('subject_id', $page->getKey())->value('comment_count'))->toBe(0);
});

it('follows the switch for the comment mode', function (): void {
    $page = discussionPage($this->withBrand());
    $subject = fn () => app(Subjects::class)->resolve('platform', 'page', $page->getKey(), null);

    expect($subject()->commentMode())->toBe(CommentMode::Open);

    $page->forceFill(['comments_enabled' => false])->save();

    expect($subject()->commentMode())->toBe(CommentMode::Off);
});

it('never puts a signed-in viewer into a cached guest response, and shows a new comment within the ttl', function (): void {
    config([
        'cache.stores.page-cache-test' => ['driver' => 'array', 'serialize' => true],
        'cache.brand_store' => 'page-cache-test',
        'platform.page_cache.enabled' => true,
        'platform.page_cache.ttl' => 60,
    ]);
    app()->forgetScopedInstances();
    $this->freezeTime();
    $page = discussionPage($this->withBrand());
    $visitor = User::factory()->create(['username' => 'pixelpaula']);
    $base = discussionBase($page);

    // A guest fills the cache.
    $this->get('/pages/fun-tournaments')->assertOk()->assertHeader('X-Page-Cache', 'miss');

    // A signed-in visitor likes and comments, and is served their own page, outside the cache.
    app()->forgetScopedInstances();
    $this->actingAs($visitor)->postJson($base.'/reaction')->assertOk();
    $this->actingAs($visitor)->postJson($base.'/comments', ['body' => 'Fun cup please'])->assertCreated();
    app()->forgetScopedInstances();
    $own = $this->actingAs($visitor)->get('/pages/fun-tournaments')->assertOk()->assertHeaderMissing('X-Page-Cache');
    expect($own->getContent())->toContain('"hasReacted":true');
    auth()->logout();

    // The guest hit holds none of it: the stored page is the one rendered for nobody.
    app()->forgetScopedInstances();
    $hit = $this->get('/pages/fun-tournaments')->assertOk()->assertHeader('X-Page-Cache', 'hit');
    $body = html_entity_decode((string) $hit->getContent());
    expect($body)->not->toContain('"hasReacted":true')
        ->not->toContain('"canReact":true')
        ->not->toContain('"canReport":true')
        ->not->toContain('"canComment":true')
        ->not->toContain('"isMine":true')
        ->not->toContain('"canDelete":true')
        ->not->toContain((string) $visitor->getKey())
        ->not->toContain('Fun cup please');

    // Within the ttl the comment is not there yet; once it ran out, the next guest sees it.
    $this->travel(61)->seconds();
    app()->forgetScopedInstances();
    $fresh = $this->get('/pages/fun-tournaments')->assertOk()->assertHeader('X-Page-Cache', 'miss');
    $freshBody = html_entity_decode((string) $fresh->getContent());
    expect($freshBody)->toContain('Fun cup please')
        ->and($freshBody)->not->toContain('"hasReacted":true')
        ->and($freshBody)->not->toContain('"isMine":true');
});
