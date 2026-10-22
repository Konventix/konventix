<?php

declare(strict_types=1);

use App\Support\TypeScript\GlobalNamespacePerModuleWriter;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Spatie\TypeScriptTransformer\Collections\TransformedCollection;
use Spatie\TypeScriptTransformer\Data\WriteableFile;
use Spatie\TypeScriptTransformer\References\CustomReference;
use Spatie\TypeScriptTransformer\Transformed\Transformed;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptAlias;
use Spatie\TypeScriptTransformer\TypeScriptNodes\TypeScriptString;

/*
|--------------------------------------------------------------------------
| Generated TypeScript types: one file per module (#579)
|--------------------------------------------------------------------------
|
| One `generated.d.ts` changed in 115 develop commits in three weeks, and
| every merge made every other open merge request conflict on it. The writer
| splits the global `Konventix` namespace into one declaration file per
| module, so two merge requests that regenerate types of different modules
| touch different files. `verify:format` proves the committed files are what
| the transformer writes; this pins how the writer lays them out.
|
*/

/**
 * @param  list<array{0: list<string>, 1: string}>  $types  location and name
 * @return array<string, string> path => contents
 */
function writeTypes(GlobalNamespacePerModuleWriter $writer, array $types): array
{
    $transformed = array_map(
        fn (array $type): Transformed => new Transformed(
            new TypeScriptAlias($type[1], new TypeScriptString),
            new CustomReference('test', implode('.', [...$type[0], $type[1]])),
            $type[0],
            writer: $writer,
        ),
        $types,
    );

    $files = $writer->output($transformed, new TransformedCollection($transformed));

    return array_combine(
        array_map(fn (WriteableFile $file): string => $file->path, $files),
        array_map(fn (WriteableFile $file): string => $file->contents, $files),
    );
}

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir().'/konventix-types-'.Str::random(8);
    mkdir($this->directory.'/generated', recursive: true);
});

afterEach(function (): void {
    (new Filesystem)->deleteDirectory($this->directory);
});

it('writes one file per module, named after its app-modules directory, in sorted order', function (): void {
    $files = writeTypes(new GlobalNamespacePerModuleWriter($this->directory), [
        [['Konventix', 'GameOps', 'Data'], 'MatchData'],
        [['Konventix', 'Commerce', 'Enums'], 'CartState'],
        [['Konventix', 'Commerce', 'Data'], 'CartData'],
        [['App', 'Data'], 'HostData'],
    ]);

    expect(array_keys($files))->toBe([
        'generated/app.d.ts',
        'generated/commerce.d.ts',
        'generated/game-ops.d.ts',
    ]);
});

it('declares only its own module inside the shared Konventix namespace', function (): void {
    $files = writeTypes(new GlobalNamespacePerModuleWriter($this->directory), [
        [['Konventix', 'GameOps', 'Data'], 'MatchData'],
        [['Konventix', 'Commerce', 'Enums'], 'CartState'],
        [['Konventix', 'Commerce', 'Data'], 'CartData'],
    ]);

    // Unformatted — PrettierFormatter indents it after the write.
    expect($files['generated/commerce.d.ts'])->toBe(<<<'TS'
        declare namespace Konventix {
        namespace Commerce {
        namespace Data {
        export type CartData = string;
        }
        namespace Enums {
        export type CartState = string;
        }
        }
        }

        TS)
        ->and($files['generated/game-ops.d.ts'])->not->toContain('Commerce');
});

it('resolves a reference to the qualified global name, whichever file holds it', function (): void {
    $writer = new GlobalNamespacePerModuleWriter($this->directory);
    $cart = new Transformed(
        new TypeScriptAlias('CartData', new TypeScriptString),
        new CustomReference('test', 'cart'),
        ['Konventix', 'Commerce', 'Data'],
    );

    expect($writer->resolveReference($cart)->qualifiedName)->toBe('Konventix.Commerce.Data.CartData');
});

it('removes the file of a module that no longer has types, and nothing else', function (): void {
    $directory = $this->directory;
    file_put_contents($directory.'/generated/commerce.d.ts', 'stale');
    file_put_contents($directory.'/generated/gone.d.ts', 'declare namespace Konventix {}');
    file_put_contents($directory.'/generated/notes.txt', 'not a declaration file');
    file_put_contents($directory.'/global.d.ts', 'hand-written, outside the subdirectory');

    writeTypes(new GlobalNamespacePerModuleWriter($directory), [
        [['Konventix', 'Commerce', 'Data'], 'CartData'],
    ]);

    // commerce.d.ts stays for WriteFilesAction to overwrite; only the
    // module that produced nothing loses its file.
    expect(file_exists($directory.'/generated/commerce.d.ts'))->toBeTrue()
        ->and(file_exists($directory.'/generated/gone.d.ts'))->toBeFalse()
        ->and(file_exists($directory.'/generated/notes.txt'))->toBeTrue()
        ->and(file_exists($directory.'/global.d.ts'))->toBeTrue();
});

it('commits module files only, and not the single file they replace', function (): void {
    $types = dirname(__DIR__, 2).'/resources/js/types';
    $modules = array_map('basename', glob(dirname(__DIR__, 2).'/app-modules/*', GLOB_ONLYDIR) ?: []);
    $files = array_map(fn (string $path): string => basename($path, '.d.ts'), glob($types.'/generated/*.d.ts') ?: []);

    // A branch from before #579 that keeps its side of the modify/delete
    // conflict brings it back, and every type would be declared twice.
    expect(file_exists($types.'/generated.d.ts'))->toBeFalse()
        ->and($files)->not->toBeEmpty()
        ->and(array_values(array_diff($files, [...$modules, 'app'])))->toBe([]);
});
