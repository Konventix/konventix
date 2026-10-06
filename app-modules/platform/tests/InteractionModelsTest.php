<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Enums\ReportResolution;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Models\InteractionReport;

it('keeps comments brand-scoped and their subject triple intact', function (): void {
    $home = $this->withBrand();
    $mine = InteractionComment::factory()->create(['module' => 'gallery', 'subject_type' => 'image']);

    $this->withBrand(Brand::factory()->create(['operator_id' => $home->operator_id, 'slug' => 'int-models-other']));
    InteractionComment::factory()->create();

    $this->withBrand($home);

    expect($mine->brand_id)->toBe($home->getKey())
        ->and($mine->state)->toBe(CommentState::Visible)
        ->and(InteractionComment::query()->forTarget('gallery', 'image', $mine->subject_id)->pluck('id')->all())->toBe([$mine->id])
        ->and($mine->isOn('gallery', 'image', $mine->subject_id))->toBeTrue();
});

it('folds a reply onto its thread root and deletes replies with the root', function (): void {
    $this->withBrand();
    $root = InteractionComment::factory()->create();
    $reply = InteractionComment::factory()->replyTo($root)->create();

    $root->delete();

    expect(InteractionComment::query()->find($reply->id))->toBeNull();
});

it('lets a person report one target once', function (): void {
    $this->withBrand();
    $report = InteractionReport::factory()->create(['reason' => ReportReason::Spam]);

    expect(fn () => InteractionReport::factory()->create([
        'reporter_user_id' => $report->reporter_user_id,
        'module' => $report->module,
        'subject_type' => $report->subject_type,
        'subject_id' => $report->subject_id,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

it('stores the spec values of every enum', function (): void {
    expect(array_column(CommentState::cases(), 'value'))->toBe(['visible', 'pending', 'hidden', 'removed'])
        ->and(array_column(CommentMode::cases(), 'value'))->toBe(['off', 'open', 'premoderated'])
        ->and(array_column(ReportReason::cases(), 'value'))->toBe(['spam', 'abuse', 'personal_rights', 'illegal', 'other'])
        ->and(array_column(ReportState::cases(), 'value'))->toBe(['open', 'upheld', 'dismissed'])
        ->and(array_column(ReportResolution::cases(), 'value'))->toBe(['hidden', 'removed', 'subject_removed', 'fields_reset', 'none']);
});
