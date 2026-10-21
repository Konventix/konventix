<?php

declare(strict_types=1);

namespace App\Support\TypeScript;

use Illuminate\Support\Str;
use Spatie\TypeScriptTransformer\Collections\TransformedCollection;
use Spatie\TypeScriptTransformer\Data\GlobalNamespaceResolvedReference;
use Spatie\TypeScriptTransformer\Data\ModuleImportResolvedReference;
use Spatie\TypeScriptTransformer\Data\WriteableFile;
use Spatie\TypeScriptTransformer\Transformed\Transformed;
use Spatie\TypeScriptTransformer\Writers\GlobalNamespaceWriter;
use Spatie\TypeScriptTransformer\Writers\Writer;

/**
 * The global `Konventix` namespace, one declaration file per module (#579).
 *
 * `Konventix\Commerce\Data\CartData` lands in `generated/commerce.d.ts` as
 * `declare namespace Konventix { namespace Commerce { namespace Data { … } } }`;
 * TypeScript merges the ambient `declare namespace` blocks of every file, so
 * `Konventix.Commerce.Data.CartData` resolves everywhere exactly as it did
 * from the single `generated.d.ts` this replaces, without an import. Each
 * file is what {@see GlobalNamespaceWriter} writes for that module's types
 * alone, so the order inside it stays the vendor's (namespaces and types
 * sorted by name). A type outside the modules namespace — `App\…` — goes to
 * the file of its first namespace segment (`app.d.ts`), one without any
 * namespace to `root.d.ts`.
 *
 * The subdirectory is the writer's alone. The transformer runs without its
 * manifest (the provider says why), and the manifest was also what removed
 * the file of a writer output that disappeared — so this writer removes every
 * `.d.ts` in the subdirectory that the current run does not produce, which is
 * what keeps a module that lost its last type from leaving stale
 * declarations behind. The subdirectory is relative to the transformer's
 * output directory, which has to exist before the run; the subdirectory is
 * created on the first write.
 */
final readonly class GlobalNamespacePerModuleWriter implements Writer
{
    private GlobalNamespaceWriter $namespaceWriter;

    public function __construct(
        private string $outputDirectory,
        private string $subdirectory = 'generated',
        private string $modulesNamespace = 'Konventix',
    ) {
        $this->namespaceWriter = new GlobalNamespaceWriter;
    }

    /**
     * @param  array<Transformed>  $transformed
     * @return array<WriteableFile>
     */
    public function output(array $transformed, TransformedCollection $transformedCollection): array
    {
        /** @var array<string, list<Transformed>> $byFile */
        $byFile = [];

        foreach ($transformed as $item) {
            $byFile[$this->fileFor($item)][] = $item;
        }

        ksort($byFile, SORT_STRING);

        $files = [];

        foreach ($byFile as $path => $items) {
            array_push($files, ...(new GlobalNamespaceWriter($path))->output($items, $transformedCollection));
        }

        $this->removeFilesOtherThan(array_keys($byFile));

        return $files;
    }

    public function resolveReference(Transformed $transformed): ModuleImportResolvedReference|GlobalNamespaceResolvedReference
    {
        return $this->namespaceWriter->resolveReference($transformed);
    }

    /**
     * `Konventix\GameOps\Data\…` → `generated/game-ops.d.ts`, after the
     * module's directory under `app-modules/`.
     */
    private function fileFor(Transformed $transformed): string
    {
        $location = $transformed->getLocation();

        $segment = match (true) {
            $location === [] => 'root',
            $location[0] === $this->modulesNamespace && isset($location[1]) => $location[1],
            default => $location[0],
        };

        return $this->subdirectory.'/'.Str::kebab($segment).'.d.ts';
    }

    /**
     * @param  list<string>  $keep  paths relative to the output directory
     */
    private function removeFilesOtherThan(array $keep): void
    {
        foreach (glob($this->outputDirectory.'/'.$this->subdirectory.'/*.d.ts') ?: [] as $file) {
            if (! in_array($this->subdirectory.'/'.basename($file), $keep, true)) {
                unlink($file);
            }
        }
    }
}
