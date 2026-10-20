<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Actions\Interactions\ReportComment;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Models\InteractionReport;
use Konventix\Platform\Models\Operator;

it('lists one row per reported target with reasons and count, and pending comments on their own', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = interactionsConsole($brand);
    $subject = interactionsSubject((string) Str::ulid());
    $comment = app(PostComment::class)->handle($subject, User::factory()->create(), 'Rude');
    app(ReportComment::class)->handle($comment, $subject, User::factory()->create(), ReportReason::Abuse, null);
    app(ReportComment::class)->handle($comment, $subject, User::factory()->create(), ReportReason::Spam, null);
    $pending = interactionsSubject((string) Str::ulid(), CommentMode::Premoderated);
    app(PostComment::class)->handle($pending, User::factory()->create(), 'Waiting');

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/moderation?brand={$brand->getKey()}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/moderation/Index')
            ->has('rows.data', 1)
            ->where('rows.data.0.reportCount', 2)
            ->where('rows.data.0.excerpt', 'Rude')
            ->where('rows.data.0.reasons', ['abuse', 'spam']));

    $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/moderation?brand={$brand->getKey()}&kind=pending")
        ->assertInertia(fn ($page) => $page->has('rows.data', 1)->where('rows.data.0.excerpt', 'Waiting'));
});

it('hides a reported comment and closes its reports in one decision', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = interactionsConsole($brand);
    $subject = interactionsSubject((string) Str::ulid());
    $comment = app(PostComment::class)->handle($subject, User::factory()->create(), 'Rude');
    app(ReportComment::class)->handle($comment, $subject, User::factory()->create(), ReportReason::Abuse, null);

    $this->actingAs($admin)
        ->post("http://{$operator->admin_host}/admin/moderation/targets/platform/comment/{$comment->id}", [
            'brand_id' => $brand->getKey(), 'decision' => 'upheld', 'resolution' => 'hidden',
        ])
        ->assertRedirect();

    expect(InteractionComment::withoutBrandScope()->find($comment->id)->state->value)->toBe('hidden');
});

it('rejects a blank reason, a misfitting resolution and an unknown decision', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = interactionsConsole($brand);
    $subject = interactionsSubject((string) Str::ulid());
    $comment = app(PostComment::class)->handle($subject, User::factory()->create(), 'Rude');
    app(ReportComment::class)->handle($comment, $subject, User::factory()->create(), ReportReason::Abuse, null);
    $url = "http://{$operator->admin_host}/admin/moderation/targets/platform/comment/{$comment->id}";

    $this->actingAs($admin)->post($url, ['brand_id' => $brand->getKey(), 'decision' => 'upheld', 'resolution' => 'removed', 'reason' => '   '])
        ->assertSessionHasErrors('reason');
    $this->actingAs($admin)->post($url, ['brand_id' => $brand->getKey(), 'decision' => 'dismissed', 'resolution' => 'hidden'])
        ->assertSessionHasErrors('resolution');
    $this->actingAs($admin)->post($url, ['brand_id' => $brand->getKey(), 'decision' => 'maybe', 'resolution' => 'none'])
        ->assertSessionHasErrors('decision');

    expect(InteractionReport::withoutBrandScope()->where('state', 'open')->count())->toBe(1);
});

it('refuses a person without the capability and a brand outside the console scope', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = interactionsConsole($brand);
    [, $editor] = interactionsConsole($brand, ['platform.access-admin'], 'admin.interactions.test');
    $foreignBrand = Brand::factory()->for(Operator::factory())->create();
    $this->withBrand($foreignBrand);
    $foreignComment = app(PostComment::class)->handle(interactionsSubject((string) Str::ulid()), User::factory()->create(), 'Elsewhere');
    $this->withBrand($brand);

    $this->actingAs($editor)->get("http://{$operator->admin_host}/admin/moderation")->assertForbidden();
    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/moderation/comments/{$foreignComment->id}/approve")->assertNotFound();
});

it('answers 404 for a foreign brand\'s report and does not list foreign reports or pending comments', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = interactionsConsole($brand);
    $foreignBrand = Brand::factory()->for(Operator::factory())->create();
    $this->withBrand($foreignBrand);
    $subject = interactionsSubject((string) Str::ulid());
    $foreign = app(PostComment::class)->handle($subject, User::factory()->create(), 'Elsewhere');
    app(ReportComment::class)->handle($foreign, $subject, User::factory()->create(), ReportReason::Spam, null);
    $foreignPending = interactionsSubject((string) Str::ulid(), CommentMode::Premoderated);
    app(PostComment::class)->handle($foreignPending, User::factory()->create(), 'Foreign waiting');
    $this->withBrand($brand);

    $this->actingAs($admin)->post("http://{$operator->admin_host}/admin/moderation/targets/platform/comment/{$foreign->id}", [
        'brand_id' => $foreignBrand->getKey(), 'decision' => 'dismissed', 'resolution' => 'none',
    ])->assertNotFound();
    expect(InteractionReport::withoutBrandScope()->where('state', 'open')->count())->toBe(1);

    foreach (['reports', 'pending'] as $kind) {
        $this->actingAs($admin)->get("http://{$operator->admin_host}/admin/moderation?kind={$kind}&brand=all")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('rows.data', 0));
    }
});

it('refuses moderating and resolving without the moderation capability', function (): void {
    $brand = $this->withBrand();
    [$operator] = interactionsConsole($brand);
    [, $editor] = interactionsConsole($brand, ['platform.access-admin']);
    $subject = interactionsSubject((string) Str::ulid());
    $comment = app(PostComment::class)->handle($subject, User::factory()->create(), 'Rude');

    $this->actingAs($editor)->post("http://{$operator->admin_host}/admin/moderation/comments/{$comment->id}/hide")->assertForbidden();
    $this->actingAs($editor)->post("http://{$operator->admin_host}/admin/moderation/targets/platform/comment/{$comment->id}", [
        'brand_id' => $brand->getKey(), 'decision' => 'dismissed', 'resolution' => 'none',
    ])->assertForbidden();
});
