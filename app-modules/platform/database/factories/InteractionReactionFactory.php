<?php

declare(strict_types=1);

namespace Konventix\Platform\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Platform\Enums\ReactionTarget;
use Konventix\Platform\Models\InteractionReaction;

/**
 * @extends Factory<InteractionReaction>
 */
class InteractionReactionFactory extends Factory
{
    protected $model = InteractionReaction::class;

    public function definition(): array
    {
        return [
            'user_id' => (string) Str::ulid(),
            'target_kind' => ReactionTarget::Subject,
            'module' => 'gallery',
            'subject_type' => 'image',
            'subject_id' => (string) Str::ulid(),
        ];
    }
}
