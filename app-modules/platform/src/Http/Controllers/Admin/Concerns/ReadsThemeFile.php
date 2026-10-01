<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin\Concerns;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use JsonException;
use Konventix\Platform\Theming\ThemeCanonicalJson;

/**
 * For console controllers that import an uploaded theme file (a brand's own
 * theme and the catalogue): the upload is checked and decoded here, its
 * envelope is the caller's `ImportBrandThemeData` to validate.
 */
trait ReadsThemeFile
{
    /**
     * @return array<string, mixed>
     */
    private function readThemeFile(Request $request): array
    {
        $validated = $request->validate([
            // A theme is a few small maps; 256 KB leaves room for any of them.
            // `mimes` is not used because a JSON body is guessed as text by
            // the sniffer and would be refused for the wrong reason.
            'file' => ['required', 'file', 'max:256'],
        ]);

        try {
            return ThemeCanonicalJson::decode((string) $validated['file']->get());
        } catch (JsonException) {
            throw ValidationException::withMessages([
                'file' => __('The file is not a JSON theme export.'),
            ]);
        }
    }
}
