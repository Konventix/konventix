<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Identity\Actions\MergeUserAccounts;
use Konventix\Identity\Models\User;
use Konventix\Platform\Hub\ActiveEventContext;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Models\AdminFavorite;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\HubAccess;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Models\InteractionReaction;
use Konventix\Platform\Models\InteractionReport;
use Konventix\Platform\Models\InteractionSubjectCounter;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\UserThemeChoice;

/**
 * #285 (spec B8): what Platform holds about a person follows an account
 * merge — comments, likes and reports, hub access, theme choices and
 * console favourites. Unique per-person rows keep the survivor's; a
 * dropped like or report is recounted on its target.
 */
it('moves comments, likes, reports, hub access, theme choices and favourites', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $subjectId = (string) Str::ulid();

    $comment = InteractionComment::factory()->create(['author_user_id' => $closed, 'subject_id' => $subjectId]);
    $like = InteractionReaction::factory()->create(['user_id' => $closed, 'module' => 'gallery', 'subject_type' => 'image', 'subject_id' => $subjectId]);
    $flag = InteractionReport::factory()->create(['reporter_user_id' => $closed, 'module' => 'gallery', 'subject_type' => 'image', 'subject_id' => $subjectId]);
    event(hubAdmitted($brand->getKey(), $closed, (string) Str::ulid()));
    $theme = Theme::factory()->create();
    themeChoiceFor($brand, $closed, $theme);
    $favourite = AdminFavorite::factory()->create(['user_id' => $closed, 'url' => '/admin/orders']);

    // A second brand's rows: the merge runs where BrandScope reads nothing,
    // so only `withoutBrandScope()` finds them.
    $other = Brand::factory()->create();
    $otherComment = InteractionComment::factory()->create(['author_user_id' => $closed, 'brand_id' => $other->getKey()]);
    $otherLike = InteractionReaction::factory()->create(['user_id' => $closed, 'brand_id' => $other->getKey()]);
    $otherFlag = InteractionReport::factory()->create(['reporter_user_id' => $closed, 'brand_id' => $other->getKey()]);
    event(hubAdmitted($other->getKey(), $closed, (string) Str::ulid()));
    themeChoiceFor($other, $closed, $theme);

    $report = identityMergeDispatch($survivor, $closed);

    expect($comment->refresh()->author_user_id)->toBe($survivor)
        ->and($like->refresh()->user_id)->toBe($survivor)
        ->and($flag->refresh()->reporter_user_id)->toBe($survivor)
        ->and($otherComment->refresh()->author_user_id)->toBe($survivor)
        ->and($otherLike->refresh()->user_id)->toBe($survivor)
        ->and($otherFlag->refresh()->reporter_user_id)->toBe($survivor)
        ->and(HubAccess::withoutBrandScope()->where('user_id', $survivor)->count())->toBe(2)
        ->and(HubAccess::withoutBrandScope()->where('user_id', $closed)->count())->toBe(0)
        ->and(UserThemeChoice::withoutBrandScope()->where('user_id', $survivor)->pluck('theme_id')->all())->toBe([$theme->getKey(), $theme->getKey()])
        ->and(UserThemeChoice::withoutBrandScope()->where('user_id', $closed)->count())->toBe(0)
        ->and($favourite->refresh()->user_id)->toBe($survivor)
        ->and(collect(identityMergeLines($report, 'platform'))->pluck('count', 'what')->all())->toBe([
            'Comments' => 2,
            'Likes' => 2,
            'Reports filed' => 2,
            'Hub access' => 2,
            'Theme choices' => 2,
            'Console favourites' => 1,
        ]);
});

it('keeps the survivor like on an item both accounts liked and recounts it', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $subjectId = (string) Str::ulid();
    $target = ['module' => 'gallery', 'subject_type' => 'image', 'subject_id' => $subjectId];
    InteractionReaction::factory()->create(['user_id' => $survivor, ...$target]);
    InteractionReaction::factory()->create(['user_id' => $closed, ...$target]);
    app(Counters::class)->recountSubject('gallery', 'image', $subjectId, $brand->getKey());
    expect(InteractionSubjectCounter::withoutBrandScope()->where($target)->value('reaction_count'))->toBe(2);

    // The same collision on a second brand's item.
    $other = Brand::factory()->create();
    $otherTarget = ['module' => 'gallery', 'subject_type' => 'image', 'subject_id' => (string) Str::ulid()];
    InteractionReaction::factory()->create(['user_id' => $survivor, 'brand_id' => $other->getKey(), ...$otherTarget]);
    InteractionReaction::factory()->create(['user_id' => $closed, 'brand_id' => $other->getKey(), ...$otherTarget]);
    app(Counters::class)->recountSubject('gallery', 'image', $otherTarget['subject_id'], $other->getKey());
    expect(InteractionSubjectCounter::withoutBrandScope()->where($otherTarget)->value('reaction_count'))->toBe(2);

    $report = identityMergeDispatch($survivor, $closed);

    expect(InteractionReaction::withoutBrandScope()->where($target)->pluck('user_id')->all())->toBe([$survivor])
        ->and(InteractionSubjectCounter::withoutBrandScope()->where($target)->value('reaction_count'))->toBe(1)
        ->and(InteractionReaction::withoutBrandScope()->where($otherTarget)->pluck('user_id')->all())->toBe([$survivor])
        ->and(InteractionSubjectCounter::withoutBrandScope()->where($otherTarget)->value('reaction_count'))->toBe(1)
        ->and(array_column(identityMergeLines($report, 'platform', 'conflicts'), 'what'))->toBe(['Like on the same item', 'Like on the same item']);
});

it('keeps the survivor hub access, theme choice and favourite and forgets both hub caches', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $eventId = (string) Str::ulid();
    event(hubAdmitted($brand->getKey(), $survivor, $eventId));
    event(hubAdmitted($brand->getKey(), $closed, $eventId));
    $survivorTheme = Theme::factory()->create();
    themeChoiceFor($brand, $survivor, $survivorTheme);
    themeChoiceFor($brand, $closed, Theme::factory()->create());
    AdminFavorite::factory()->create(['user_id' => $survivor, 'url' => '/admin/orders', 'position' => 0]);
    AdminFavorite::factory()->create(['user_id' => $closed, 'url' => '/admin/orders', 'position' => 0]);
    AdminFavorite::factory()->create(['user_id' => $closed, 'url' => '/admin/users', 'position' => 0]);
    Cache::put(ActiveEventContext::key($brand->getKey(), $survivor), 'stale');
    Cache::put(ActiveEventContext::key($brand->getKey(), $closed), 'stale');

    $report = identityMergeDispatch($survivor, $closed);

    expect(HubAccess::withoutBrandScope()->where('event_id', $eventId)->pluck('user_id')->all())->toBe([$survivor])
        ->and(UserThemeChoice::withoutBrandScope()->where('user_id', $closed)->exists())->toBeFalse()
        ->and(UserThemeChoice::withoutBrandScope()->where('user_id', $survivor)->pluck('theme_id')->all())->toBe([$survivorTheme->getKey()])
        ->and(AdminFavorite::query()->where('user_id', $survivor)->orderBy('position')->pluck('url')->all())->toBe(['/admin/orders', '/admin/users'])
        ->and(Cache::has(ActiveEventContext::key($brand->getKey(), $survivor)))->toBeFalse()
        ->and(Cache::has(ActiveEventContext::key($brand->getKey(), $closed)))->toBeFalse()
        ->and(array_column(identityMergeLines($report, 'platform', 'conflicts'), 'what'))->toBe([
            'Hub access to the same event',
            'Theme choice on the same brand',
            'Console favourite for the same page',
        ]);
});

it('changes nothing when the merge is delivered again', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    InteractionComment::factory()->create(['author_user_id' => $closed]);

    identityMergeDispatch($survivor, $closed);

    expect(identityMergeDispatch($survivor, $closed)->toArray())->toBe(['moved' => [], 'conflicts' => []]);
});

it('keeps the survivor report and recounts the target it had both accounts report', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $target = ['module' => 'gallery', 'subject_type' => 'image', 'subject_id' => (string) Str::ulid()];
    InteractionReport::factory()->create(['reporter_user_id' => $survivor, ...$target]);
    InteractionReport::factory()->create(['reporter_user_id' => $closed, ...$target]);
    app(Counters::class)->recountSubject('gallery', 'image', $target['subject_id'], $brand->getKey());
    expect(InteractionSubjectCounter::withoutBrandScope()->where($target)->value('open_report_count'))->toBe(2);

    $report = identityMergeDispatch($survivor, $closed);

    expect(InteractionReport::withoutBrandScope()->where($target)->pluck('reporter_user_id')->all())->toBe([$survivor])
        ->and(InteractionSubjectCounter::withoutBrandScope()->where($target)->value('open_report_count'))->toBe(1)
        ->and(array_column(identityMergeLines($report, 'platform', 'conflicts'), 'what'))->toBe(['Report on the same item']);
});

it('recounts a comment both accounts liked', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $comment = InteractionComment::factory()->create();
    $target = ['module' => InteractionComment::PLATFORM_MODULE, 'subject_type' => InteractionComment::COMMENT_TYPE, 'subject_id' => $comment->getKey()];
    InteractionReaction::factory()->create(['user_id' => $survivor, ...$target]);
    InteractionReaction::factory()->create(['user_id' => $closed, ...$target]);
    app(Counters::class)->recountComment($comment);
    expect($comment->refresh()->reaction_count)->toBe(2);

    identityMergeDispatch($survivor, $closed);

    expect($comment->refresh()->reaction_count)->toBe(1);
});

it('recounts a comment both accounts reported', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $comment = InteractionComment::factory()->create();
    $target = ['module' => InteractionComment::PLATFORM_MODULE, 'subject_type' => InteractionComment::COMMENT_TYPE, 'subject_id' => $comment->getKey()];
    InteractionReport::factory()->create(['reporter_user_id' => $survivor, ...$target]);
    InteractionReport::factory()->create(['reporter_user_id' => $closed, ...$target]);
    app(Counters::class)->recountComment($comment);
    expect($comment->refresh()->report_count)->toBe(2);

    $report = identityMergeDispatch($survivor, $closed);

    expect($comment->refresh()->report_count)->toBe(1)
        ->and(array_column(identityMergeLines($report, 'platform', 'conflicts'), 'what'))->toBe(['Report on the same item']);
});

it('forgets the hub caches only once the merge commits', function (): void {
    $brand = $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    event(hubAdmitted($brand->getKey(), $closed, (string) Str::ulid()));
    $keys = [ActiveEventContext::key($brand->getKey(), $survivor), ActiveEventContext::key($brand->getKey(), $closed)];

    foreach ($keys as $key) {
        Cache::put($key, 'warm');
    }

    DB::transaction(function () use ($survivor, $closed, $keys): void {
        identityMergeDispatch($survivor, $closed);

        foreach ($keys as $key) {
            expect(Cache::get($key))->toBe('warm');
        }
    });

    foreach ($keys as $key) {
        expect(Cache::has($key))->toBeFalse();
    }
});

it('previews a merge without moving anything or forgetting the hub caches', function (): void {
    $brand = $this->withBrand();
    $survivor = User::factory()->create(['email' => 'kept@platformmerge.test']);
    $closed = User::factory()->create(['email' => 'closed@platformmerge.test']);
    $admin = User::factory()->create();
    $comment = InteractionComment::factory()->create(['author_user_id' => $closed->getKey()]);
    event(hubAdmitted($brand->getKey(), $closed->getKey(), (string) Str::ulid()));
    Cache::put(ActiveEventContext::key($brand->getKey(), $closed->getKey()), 'warm');

    $report = app(MergeUserAccounts::class)->preview($survivor, 'closed@platformmerge.test', $admin);

    expect(array_column(identityMergeLines($report, 'platform'), 'what'))->toBe(['Comments', 'Hub access'])
        ->and($comment->refresh()->author_user_id)->toBe((string) $closed->getKey())
        ->and(HubAccess::withoutBrandScope()->where('user_id', $closed->getKey())->count())->toBe(1)
        ->and(Cache::get(ActiveEventContext::key($brand->getKey(), $closed->getKey())))->toBe('warm');
});
