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
use Konventix\Platform\Data\CatalogueThemeData;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\CompileThemeStylesheet;
use Konventix\Platform\Theming\ThemeDocumentValidator;

/**
 * Adds a theme to the operator's catalogue (D-THM-04): validated like every
 * theme (ADR-0008, ADR-0055) and compiled in the same transaction.
 *
 * Capability: platform.manage-theme-catalogue (checked by the dispatcher).
 */
final class CreateCatalogueTheme implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function __construct(
        private readonly ThemeDocumentValidator $validator,
        private readonly CompileThemeStylesheet $compile,
    ) {}

    public function handle(CatalogueThemeData $data, ?string $createdByUserId): Theme
    {
        $document = $data->toDocument();

        $this->validator->validate($document);

        return DB::transaction(function () use ($data, $document, $createdByUserId): Theme {
            $theme = new Theme(['name' => trim($data->name), 'document' => $document]);
            $theme->scope = Theme::SCOPE_CATALOGUE;
            $theme->created_by_user_id = $createdByUserId;
            $theme->save();

            AfterCommit::dispatch(new PlatformActionRecorded('platform.theme-created', (string) $theme->getKey(), null, ['name' => $theme->name]));

            return $this->compile->handle($theme);
        });
    }
}
