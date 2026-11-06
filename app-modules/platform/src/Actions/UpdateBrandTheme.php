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
use Konventix\Platform\Data\BrandThemeData;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\CompileThemeStylesheet;
use Konventix\Platform\Theming\EnsureBrandTheme;
use Konventix\Platform\Theming\ThemeDocumentValidator;

/**
 * Saves a brand's own theme (ADR-0008, ADR-0074): validates the v3 document
 * — refused, not warned about, by `ThemeDocumentValidator` — stores it on
 * the brand's brand theme and compiles the stylesheet onto the same row in
 * the same transaction, so a compile that fails rolls the save back
 * (spec §7).
 *
 * The colour maps are also mirrored into the pre-v3 columns: a rollback of
 * the release renders the brand's colours from them, and they are dropped
 * in a later cleanup (plan "Resolved" 16).
 *
 * Capability: platform.manage-brand-theme (checked by the dispatcher, like
 * CreateBrand's).
 */
final class UpdateBrandTheme implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageBrandTheme;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function __construct(
        private readonly ThemeDocumentValidator $validator,
        private readonly EnsureBrandTheme $ensureBrandTheme,
        private readonly CompileThemeStylesheet $compile,
    ) {}

    public function handle(Brand $brand, BrandThemeData $data): Theme
    {
        $document = $data->toDocument();

        $this->validator->validate($document);

        return DB::transaction(function () use ($brand, $document): Theme {
            $theme = $this->ensureBrandTheme->handle($brand);
            $theme->document = $document;
            $theme->save();

            $brand->update([
                'theme_tokens' => $document->tokens,
                'theme_tokens_dark' => $document->darkTokens,
            ]);

            AfterCommit::dispatch(new PlatformActionRecorded('platform.brand-theme-saved', (string) $brand->getKey(), (string) $brand->getKey(), ['theme' => (string) $theme->getKey()]));

            return $this->compile->handle($theme);
        });
    }
}
