<?php

declare(strict_types=1);

use Konventix\Content\Enums\Audience;
use Konventix\Content\Models\ContentEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Interactions\Subjects;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

it('opens comments on a live entry that enables them and follows its audience', function (): void {
    $this->withBrand();
    $open = ContentEntry::factory()->published()->create(['comments_enabled' => true, 'audience' => Audience::Everyone]);
    $members = ContentEntry::factory()->published()->create(['comments_enabled' => false, 'audience' => Audience::LoggedIn]);
    $draft = ContentEntry::factory()->create(['comments_enabled' => true]);
    $subjects = app(Subjects::class);

    expect($subjects->resolve('content', 'entry', $open->id, null)->commentMode())->toBe(CommentMode::Open)
        ->and($subjects->resolve('content', 'entry', $members->id, User::factory()->create())->commentMode())->toBe(CommentMode::Off)
        ->and(fn () => $subjects->resolve('content', 'entry', $members->id, null))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $subjects->resolve('content', 'entry', $draft->id, null))->toThrow(NotFoundHttpException::class)
        ->and($subjects->resolve('content', 'entry', $open->id, null)->describe()->url)->toBe('/news/'.$open->slug);
});
