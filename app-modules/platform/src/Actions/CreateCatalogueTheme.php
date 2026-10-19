<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Data\CatalogueThemeData;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\CompileThemeStylesheet;
use Konventix\Platform\Theming\ThemeDocumentValidator;

/**
 * Adds a theme to the operator's catalogue (D-THM-04): validated like every
 * theme (ADR-0008, ADR-0055) and compiled in the same transaction.
 *
 * Capability: platform.manage-theme-catalogue (checked at the controller).
 */
final class CreateCatalogueTheme
{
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

            return $this->compile->handle($theme);
        });
    }
}
