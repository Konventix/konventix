<?php

declare(strict_types=1);

use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\ApproveComment;
use Konventix\Platform\Actions\Interactions\DeleteOwnComment;
use Konventix\Platform\Actions\Interactions\HideComment;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Actions\Interactions\ReactToComment;
use Konventix\Platform\Actions\Interactions\ReactToSubject;
use Konventix\Platform\Actions\Interactions\RemoveComment;
use Konventix\Platform\Actions\Interactions\ReportComment;
use Konventix\Platform\Actions\Interactions\ReportSubject;
use Konventix\Platform\Actions\Interactions\ResolveReport;
use Konventix\Platform\Actions\Interactions\UnreactToComment;
use Konventix\Platform\Actions\Interactions\UnreactToSubject;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Enums\ReportResolution;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Queries\ModerationCommentsQuery;

/**
 * Step-5 R58/R59: a participant comments, reacts and reports only as
 * themselves; moderation needs its capability; the console's moderation and
 * diagnostics entries carry no permission string.
 */
function interactionsNavigationEntry(string $url): NavigationItem
{
    $items = (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));

    return collect($items)->first(fn (NavigationItem $item): bool => $item->module === 'platform' && $item->url === $url);
}

it('refuses a person acting as somebody else on a subject', function (string $action, Closure $arguments): void {
    $this->withBrand();
    interactionsFakeSubjectType(['s-1'], ['s-1']);
    $victim = User::factory()->create();
    $stranger = User::factory()->create();
    $this->actingAs($stranger);

    expect(fn () => app(ActionDispatcher::class)->dispatch($action, ...$arguments($victim)))
        ->toThrow(AuthorizationDenied::class);
})->with([
    'comment' => [PostComment::class, fn (User $victim): array => [interactionsSubject('s-1'), $victim, 'Hello']],
    'react' => [ReactToSubject::class, fn (User $victim): array => [interactionsSubject('s-1'), $victim]],
    'report' => [ReportSubject::class, fn (User $victim): array => [interactionsSubject('s-1'), $victim, ReportReason::Spam, null]],
    'unreact' => [UnreactToSubject::class, fn (User $victim): array => [interactionsSubject('s-1'), $victim]],
    'delete own comment' => [DeleteOwnComment::class, fn (User $victim): array => [new InteractionComment, interactionsSubject('s-1'), $victim]],
    'react to comment' => [ReactToComment::class, fn (User $victim): array => [new InteractionComment, interactionsSubject('s-1'), $victim]],
    'unreact to comment' => [UnreactToComment::class, fn (User $victim): array => [new InteractionComment, interactionsSubject('s-1'), $victim]],
    'report comment' => [ReportComment::class, fn (User $victim): array => [new InteractionComment, interactionsSubject('s-1'), $victim, ReportReason::Spam, null]],
]);

it('lets a person react as themselves through the dispatcher', function (): void {
    $this->withBrand();
    interactionsFakeSubjectType(['s-2'], ['s-2']);
    $fan = User::factory()->create();
    $this->actingAs($fan);

    expect(app(ActionDispatcher::class)->dispatch(ReactToSubject::class, interactionsSubject('s-2'), $fan))->toBe(1);
});

it('refuses each moderation Action without the capability', function (string $action, Closure $arguments): void {
    platformAssertDenied($action, ...$arguments());
})->with([
    'approve' => [ApproveComment::class, fn (): array => [null, 'moderator']],
    'hide' => [HideComment::class, fn (): array => [null, 'moderator']],
    'remove' => [RemoveComment::class, fn (): array => [null, 'moderator']],
    'resolve' => [ResolveReport::class, fn (): array => ['brand', 'fixture', 'thing', 'id', ReportState::Upheld, ReportResolution::None, 'moderator']],
]);

it('names the page Query of Moderation and gates the diagnostics entries without a permission string', function (): void {
    expect(interactionsNavigationEntry('/admin/moderation')->query)->toBe(ModerationCommentsQuery::class)
        ->and(interactionsNavigationEntry('/admin/moderation')->permission)->toBeNull()
        ->and(interactionsNavigationEntry('/admin/health')->permission)->toBeNull()
        ->and(interactionsNavigationEntry('/admin/health')->visible)->not->toBeNull();
});
