<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Actions\Concerns\ChecksConsoleScope;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\CompileThemeStylesheet;

/**
 * Copies a theme into the catalogue (spec §4 "duplicate") — a catalogue
 * theme to start a variant. The action also accepts a brand's own theme; the
 * console shares a brand theme by export, then catalogue import. The source was valid when it was saved, so the copy is not
 * validated again.
 *
 * Capability: platform.manage-theme-catalogue (checked by the dispatcher).
 */
final class DuplicateTheme implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageThemeCatalogue;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActAsOperator($actor);
    }

    public function __construct(private readonly CompileThemeStylesheet $compile) {}

    public function handle(Theme $source, ?string $createdByUserId): Theme
    {
        return DB::transaction(function () use ($source, $createdByUserId): Theme {
            $copy = new Theme([
                'name' => rtrim(mb_substr(__('Copy of :name', ['name' => $source->name]), 0, 80)),
                'document' => $source->document,
            ]);
            $copy->scope = Theme::SCOPE_CATALOGUE;
            $copy->created_by_user_id = $createdByUserId;
            $copy->save();

            AfterCommit::dispatch(new PlatformActionRecorded('platform.theme-duplicated', (string) $copy->getKey(), null, ['source' => (string) $source->getKey()]));

            return $this->compile->handle($copy);
        });
    }
}
