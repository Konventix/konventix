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
use LogicException;

/**
 * Saves a catalogue theme (D-THM-04). Every brand that offers it, and every
 * member who chose it, gets the new stylesheet on their next page.
 *
 * Capability: platform.manage-theme-catalogue (checked by the dispatcher).
 */
final class UpdateCatalogueTheme implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function handle(Theme $theme, CatalogueThemeData $data): Theme
    {
        if (! $theme->isCatalogue()) {
            throw new LogicException('A brand theme is saved through UpdateBrandTheme.');
        }

        $document = $data->toDocument();

        $this->validator->validate($document);

        return DB::transaction(function () use ($theme, $data, $document): Theme {
            $theme->fill(['name' => trim($data->name), 'document' => $document])->save();

            AfterCommit::dispatch(new PlatformActionRecorded('platform.theme-updated', (string) $theme->getKey(), null, ['name' => $theme->name]));

            return $this->compile->handle($theme);
        });
    }
}
