<?php

declare(strict_types=1);

namespace Konventix\Platform\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Platform\Enums\CommentState;
use Konventix\Platform\Models\InteractionComment;

/**
 * @extends Factory<InteractionComment>
 */
class InteractionCommentFactory extends Factory
{
    protected $model = InteractionComment::class;

    public function definition(): array
    {
        return [
            'module' => 'gallery',
            'subject_type' => 'image',
            'subject_id' => (string) Str::ulid(),
            'author_user_id' => (string) Str::ulid(),
            'body' => fake()->sentence(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (InteractionComment $comment): void {
            $comment->state ??= CommentState::Visible;
        });
    }

    /** The `state` column — the factory's own `state()` sets attributes. */
    public function inState(CommentState $state): static
    {
        return $this->afterMaking(fn (InteractionComment $comment) => $comment->state = $state);
    }

    public function replyTo(InteractionComment $root): static
    {
        return $this->state(fn (): array => [
            'module' => $root->module,
            'subject_type' => $root->subject_type,
            'subject_id' => $root->subject_id,
            'parent_id' => $root->id,
        ]);
    }
}
