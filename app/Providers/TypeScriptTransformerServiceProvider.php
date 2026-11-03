<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\TypeScript\GlobalNamespacePerModuleWriter;
use Spatie\LaravelTypeScriptTransformer\TypeScriptTransformerApplicationServiceProvider as BaseTypeScriptTransformerServiceProvider;
use Spatie\TypeScriptTransformer\Formatters\PrettierFormatter;
use Spatie\TypeScriptTransformer\Transformers\AttributedClassTransformer;
use Spatie\TypeScriptTransformer\Transformers\EnumTransformer;
use Spatie\TypeScriptTransformer\TypeScriptTransformerConfigFactory;

/**
 * ADR-0009: `Data` classes are the single source for validation, Inertia props
 * and TypeScript. Types are generated from every module's `src/Data` and
 * `src/Enums` (plus the host `app/`) into resources/js/types/generated/, one
 * `<module>.d.ts` per module (#579) — never hand-written.
 *
 * Regenerate with `composer types:generate` after changing a Data class or an
 * enum marked #[TypeScript]; `verify:format` fails when the committed files
 * differ from what that writes.
 *
 * Without the manifest: it only let the transformer skip a file whose
 * unformatted output hashed the same as last time, so a file git had changed
 * underneath it (a rebase, a checkout) stayed as git left it while the command
 * reported "All done!". Every run now writes and formats every file — about a
 * second — and the output depends on the PHP sources alone.
 */
class TypeScriptTransformerServiceProvider extends BaseTypeScriptTransformerServiceProvider
{
    protected function configure(TypeScriptTransformerConfigFactory $config): void
    {
        $outputDirectory = resource_path('js/types');

        $config
            ->transformer(AttributedClassTransformer::class)
            ->transformer(EnumTransformer::class)
            ->transformDirectories(
                app_path(),
                ...glob(base_path('app-modules/*/src/Data')) ?: [],
                ...glob(base_path('app-modules/*/src/Enums')) ?: [],
                // `RoomSubjectKind` lives with the registry that owns it
                // (ADR-0078), not in an `Enums` directory.
                ...glob(base_path('app-modules/platform/src/Rooms')) ?: [],
                // The pickup handover contract's payloads (ADR-0087 point 6)
                // live with the contract, and the entrance app reads them.
                ...glob(base_path('app-modules/platform/src/Fulfillment')) ?: [],
                // `NoticeDelivery` lives with the notice chain surface it is
                // part of (#649 AP3), which other modules import as a whole.
                ...glob(base_path('app-modules/messaging/src/Notices')) ?: [],
            )
            ->outputDirectory($outputDirectory)
            ->writer(new GlobalNamespacePerModuleWriter($outputDirectory, 'generated'))
            ->withoutManifest()
            ->formatter(PrettierFormatter::class);
    }
}
