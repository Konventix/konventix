<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Platform\Actions\DeleteThemeFont;
use Konventix\Platform\Actions\StoreThemeFont;
use Konventix\Platform\Actions\UpdateThemeFont;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\ThemeFontData;
use Konventix\Platform\Data\ThemeFontUpdateData;
use Konventix\Platform\Data\ThemeFontUploadData;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Queries\ThemeFontsQuery;
use Konventix\Platform\Theming\ThemeUsage;

/**
 * The operator's font list through the token API (#741): the console's font
 * page (`Admin\ThemeFontAdminController`) over the same Query and Actions
 * (`platform.manage-theme-catalogue`, operator-only). A font is a WOFF2 file
 * stored on the operator's media disk and offered to every brand; the file is
 * checked by its content (the WOFF2 signature), not by what the client calls
 * it, and is served only as a font by its extension. Uploading is API only (a
 * file is a binary part), with the upload limiter of the media upload.
 */
final class ThemeFontApiController
{
    #[Endpoint(summary: 'List the fonts by family with their weights, styles, file size and whether a theme uses them')]
    #[Returns(list: true, data: ThemeFontData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher, ThemeUsage $usage): JsonResponse
    {
        $page = $dispatcher->query(ThemeFontsQuery::class)->orderBy('family')->orderBy('display_name')->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 100)));
        $inUse = $usage->familiesInUse();

        return ListEnvelope::from($page, fn (ThemeFont $font): array => ThemeFontData::ofModels([$font], $inUse)[0]->toArray());
    }

    #[Endpoint(summary: 'Upload a WOFF2 font (up to 2 MB) with its name, CSS family, weights and styles', errors: ['validation_failed'], multipart: ['file' => 'file!', 'displayName' => 'string!', 'family' => 'string!', 'weights' => 'string[]!', 'styles' => 'string[]!'])]
    #[Returns(data: ThemeFontData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher, ThemeUsage $usage): JsonResponse
    {
        $data = ThemeFontUploadData::validateAndCreate($request->all());

        // No uploader id: the audit entry names the token, and a token is no user row.
        $font = $dispatcher->dispatch(StoreThemeFont::class, $data, null);

        return response()->json(['data' => ThemeFontData::ofModels([$font], $usage->familiesInUse())[0]->toArray()], 201);
    }

    #[Endpoint(summary: 'Replace a font\'s name, family, weights and styles; the family cannot change while a theme uses it', errors: ['validation_failed', 'not_found'], request: ThemeFontUpdateData::class)]
    #[Returns(data: ThemeFontData::class)]
    public function update(Request $request, string $font, ActionDispatcher $dispatcher, ThemeUsage $usage): JsonResponse
    {
        $row = $dispatcher->query(ThemeFontsQuery::class)->findOrFail($font);
        $data = ThemeFontUpdateData::validateAndCreate($request->all());

        return response()->json(['data' => ThemeFontData::ofModels([$dispatcher->dispatch(UpdateThemeFont::class, $row, $data)], $usage->familiesInUse())[0]->toArray()]);
    }

    #[Endpoint(summary: 'Delete a font; refused with 422 while a theme uses its family', errors: ['validation_failed', 'not_found'], noContent: true)]
    public function destroy(string $font, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->dispatch(DeleteThemeFont::class, $dispatcher->query(ThemeFontsQuery::class)->findOrFail($font));

        return response()->noContent();
    }
}
