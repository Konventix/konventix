<?php

declare(strict_types=1);

namespace Konventix\Platform\Console\Commands;

use Illuminate\Console\Command;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\CompileThemeStylesheet;
use Konventix\Platform\Theming\EnsureBrandTheme;
use Throwable;

/**
 * The theme catalogue's deploy step (ADR-0074; spec §3 "Migration"; plan
 * "Resolved" 7). Every brand gets its v3 brand theme, built from the
 * pre-v3 `theme_tokens`/`theme_tokens_dark` columns, and every theme is
 * compiled: a row without a stored stylesheet (`css` null — written before
 * the stylesheet moved into the database) or with a stale hash (a newer
 * compiler declares more) gets its current bytes and hash.
 *
 * Idempotent and cheap on a second run: `EnsureBrandTheme` finds the row,
 * `CompileThemeStylesheet` compiles the same bytes and writes nothing.
 * `konventix:migrate` runs it after the migrations, before the web role
 * serves the root template that links the stylesheets; with
 * AUTO_MIGRATE=false the operator runs it by hand (docs/operations.md,
 * "Themes").
 *
 * It gates every role, so one brand or theme that fails (a document that
 * no longer reads as v3, a database hiccup) is reported and counted, never
 * allowed to abort the deploy: the command still exits 0 and the next run
 * retries.
 */
final class BackfillThemesCommand extends Command
{
    protected $signature = 'themes:backfill';

    protected $description = 'Give every brand its v3 brand theme from the pre-v3 token columns and compile every theme stylesheet that is missing or stale';

    public function handle(EnsureBrandTheme $ensureBrandTheme, CompileThemeStylesheet $compile): int
    {
        $created = 0;
        $failed = 0;

        Brand::query()->orderBy('id')->each(function (Brand $brand) use ($ensureBrandTheme, &$created, &$failed): void {
            try {
                $existed = Theme::query()->brandThemeOf((string) $brand->getKey())->exists();

                $ensureBrandTheme->handle($brand);

                if (! $existed) {
                    $created++;
                }
            } catch (Throwable $e) {
                report($e);
                $this->error(sprintf('Brand %s: %s', $brand->getKey(), $e->getMessage()));
                $failed++;
            }
        });

        $checked = 0;

        Theme::query()->orderBy('id')->each(function (Theme $theme) use ($compile, &$checked, &$failed): void {
            try {
                $compile->handle($theme);
                $checked++;
            } catch (Throwable $e) {
                report($e);
                $this->error(sprintf('Theme %s: %s', $theme->getKey(), $e->getMessage()));
                $failed++;
            }
        });

        $this->info(sprintf('Themes: %d brand theme(s) created, %d stylesheet(s) checked, %d failed.', $created, $checked, $failed));

        return self::SUCCESS;
    }
}
