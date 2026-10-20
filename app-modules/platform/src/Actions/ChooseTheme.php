<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\UserThemeChoice;
use Konventix\Platform\Theming\ThemeSelectionResolver;

/**
 * Stores a signed-in member's theme for one brand (D-THM-07): one of the
 * brand's selectable themes, with the brand's current generation, or no
 * choice at all (null — the brand default). The generation is read under a
 * shared lock on the brand row, so a reset running at the same moment
 * (which holds an exclusive lock) is either fully before or fully after.
 */
final class ChooseTheme implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /** Step 5 (R52): a member picks their own theme. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System
            || ($actor->type === ActorType::User && ($arguments[1] ?? null) === $actor->id);
    }

    public function __construct(private readonly ThemeSelectionResolver $selection) {}

    public function handle(Brand $brand, string $userId, ?string $themeId): void
    {
        DB::transaction(function () use ($brand, $userId, $themeId): void {
            // After the outermost commit; dropped on rollback.
            DB::afterCommit(static function () use ($brand, $userId): void {
                app(BrandCache::class)->forget($brand->getKey(), ThemeSelectionResolver::choiceKey($userId));
            });

            $generation = (int) Brand::query()->whereKey($brand->getKey())->sharedLock()->value('theme_generation');

            if ($themeId === null) {
                UserThemeChoice::withoutBrandScope()
                    ->forBrand((string) $brand->getKey())
                    ->where('user_id', $userId)
                    ->delete();

                return;
            }

            $selectable = $this->selection->selectableThemes($brand)
                ->map(static fn (Theme $theme): string => (string) $theme->getKey())
                ->all();

            if (! in_array($themeId, $selectable, true)) {
                throw ValidationException::withMessages(['themeId' => __('This theme is not offered here.')]);
            }

            // One statement: two concurrent first choices cannot collide on
            // the (brand_id, user_id) unique index, and an existing row keeps
            // its id and created_at.
            $now = now();

            UserThemeChoice::withoutBrandScope()->upsert(
                [[
                    'id' => (string) Str::ulid(),
                    'user_id' => $userId,
                    'brand_id' => (string) $brand->getKey(),
                    'theme_id' => $themeId,
                    'generation' => $generation,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]],
                uniqueBy: ['brand_id', 'user_id'],
                update: ['theme_id', 'generation', 'updated_at'],
            );
        });
    }
}
