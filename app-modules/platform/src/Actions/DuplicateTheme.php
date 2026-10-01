<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Models\Theme;

/**
 * Copies a theme into the catalogue (spec §4 "duplicate") — a catalogue
 * theme to start a variant, or a brand's own theme to share it with every
 * brand. The source was valid when it was saved, so the copy is not
 * validated again.
 *
 * Capability: platform.manage-theme-catalogue (checked at the controller).
 */
final class DuplicateTheme
{
    public function __construct(private readonly CompileThemeStylesheet $compile) {}

    public function handle(Theme $source, ?string $createdByUserId): Theme
    {
        return DB::transaction(function () use ($source, $createdByUserId): Theme {
            $copy = new Theme([
                'name' => mb_substr(__('Copy of :name', ['name' => $source->name]), 0, 80),
                'document' => $source->document,
            ]);
            $copy->scope = Theme::SCOPE_CATALOGUE;
            $copy->created_by_user_id = $createdByUserId;
            $copy->save();

            return $this->compile->handle($copy);
        });
    }
}
