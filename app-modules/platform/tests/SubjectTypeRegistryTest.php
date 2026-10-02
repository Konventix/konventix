<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\InteractionKind;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Interactions\SubjectTypeRegistry;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

it('refuses a second registration of the same module and type', function (): void {
    $registry = new SubjectTypeRegistry;
    $registry->register(interactionsFakeSubjectType([]));

    expect(fn () => $registry->register(interactionsFakeSubjectType([])))->toThrow(InvalidArgumentException::class);
});

it('answers 404 for an unknown type, an unknown id and an id the viewer may not see', function (): void {
    $this->withBrand();
    $visible = (string) Str::ulid();
    $hidden = (string) Str::ulid();
    app(SubjectTypeRegistry::class)->register(interactionsFakeSubjectType([$visible], [$hidden]));
    $subjects = app(Subjects::class);

    expect(fn () => $subjects->resolve('nobody', 'thing', $visible, null))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $subjects->resolve('fixture', 'thing', (string) Str::ulid(), null))->toThrow(NotFoundHttpException::class)
        ->and(fn () => $subjects->resolve('fixture', 'thing', $hidden, null))->toThrow(NotFoundHttpException::class)
        ->and($subjects->resolve('fixture', 'thing', $visible, null)->id)->toBe($visible);
});

it('treats a subject type of a module switched off for the brand as unknown', function (): void {
    $this->withBrand();
    $id = (string) Str::ulid();
    // `community` is gateable and off unless activated.
    app(SubjectTypeRegistry::class)->register(interactionsFakeSubjectType([$id], module: 'community'));

    expect(fn () => app(Subjects::class)->resolve('community', 'thing', $id, null))->toThrow(NotFoundHttpException::class);

    $this->activateModule('community');

    expect(app(Subjects::class)->resolve('community', 'thing', $id, null)->module())->toBe('community');
});

it('switches comments off for a subject type that does not allow them', function (): void {
    $this->withBrand();
    $id = (string) Str::ulid();
    app(SubjectTypeRegistry::class)->register(interactionsFakeSubjectType([$id], mode: CommentMode::Open, allows: [InteractionKind::Report]));

    $subject = app(Subjects::class)->resolve('fixture', 'thing', $id, null);

    expect($subject->commentMode())->toBe(CommentMode::Off)
        ->and($subject->allows(InteractionKind::React))->toBeFalse()
        ->and($subject->allows(InteractionKind::Report))->toBeTrue();
});
