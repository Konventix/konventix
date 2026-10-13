<?php

declare(strict_types=1);

use Illuminate\Foundation\Vite;
use Illuminate\Foundation\ViteManifestNotFoundException;
use Illuminate\Support\Facades\File;
use Konventix\Platform\Frontend\MemoizedVite;

beforeEach(function (): void {
    MemoizedVite::flushMemo();
    $this->dir = 'build-memo-'.bin2hex(random_bytes(4));
    File::ensureDirectoryExists(public_path($this->dir));
    $this->writeManifest = function (string $extra = ''): void {
        File::put(public_path($this->dir.'/manifest.json'), json_encode([
            'resources/js/app.ts' => ['file' => 'assets/app.js', 'src' => 'resources/js/app.ts', 'isEntry' => true, 'imports' => ['_shared.js'], 'css' => ['assets/app.css']],
            'resources/css/app.css' => ['file' => 'assets/app2.css', 'src' => 'resources/css/app.css', 'isEntry' => true],
            'resources/js/pages/A.vue' => ['file' => 'assets/a.js', 'src' => 'resources/js/pages/A.vue', 'isEntry' => true, 'imports' => ['_shared.js']],
            '_shared.js' => ['file' => 'assets/shared.js', 'css' => ['assets/shared.css']],
        ]).$extra);
    };
    ($this->writeManifest)();
    $this->make = function (string $class, ?string $nonce = null) {
        $vite = new $class;
        $vite->useBuildDirectory($this->dir);
        $vite->useHotFile(public_path($this->dir.'/hot'));
        if ($nonce !== null) {
            $vite->useCspNonce($nonce);
        }

        return $vite;
    };
});

afterEach(function (): void {
    File::deleteDirectory(public_path($this->dir));
    MemoizedVite::flushMemo();
});

$entries = ['resources/css/app.css', 'resources/js/app.ts', 'resources/js/pages/A.vue'];

it('is bound in place of the framework Vite', function (): void {
    expect(app(Vite::class))->toBeInstanceOf(MemoizedVite::class);
});

it('renders byte-identical output on a hit', function () use ($entries): void {
    $expected = ($this->make)(Vite::class, 'abc+/=')($entries)->toHtml();
    $memo = ($this->make)(MemoizedVite::class, 'abc+/=');

    expect($memo($entries)->toHtml())->toBe($expected)
        ->and($memo($entries)->toHtml())->toBe($expected)
        ->and(MemoizedVite::memoSize())->toBe(1);

    $plain = ($this->make)(Vite::class)($entries)->toHtml();
    $noNonce = ($this->make)(MemoizedVite::class);
    expect($noNonce($entries)->toHtml())->toBe($plain)
        ->and($noNonce($entries)->toHtml())->toBe($plain);
});

it('gives every call its own nonce and never leaks the placeholder', function () use ($entries): void {
    $memo = ($this->make)(MemoizedVite::class, 'first-nonce');
    $first = $memo($entries)->toHtml();
    $memo->useCspNonce('second-nonce');
    $second = $memo($entries)->toHtml();

    expect($first)->toContain('nonce="first-nonce"')->not->toContain('second-nonce')->not->toContain('vite-nonce-')
        ->and($second)->toContain('nonce="second-nonce"')->not->toContain('first-nonce')->not->toContain('vite-nonce-')
        ->and($memo->cspNonce())->toBe('second-nonce');
});

it('restores the same preloaded assets on a hit as a miss produces', function () use ($entries): void {
    $reference = ($this->make)(Vite::class, 'n1');
    $reference($entries);

    $miss = ($this->make)(MemoizedVite::class, 'n1');
    $miss($entries);
    $hit = ($this->make)(MemoizedVite::class, 'n1');
    $hit($entries);

    expect($miss->preloadedAssets())->toBe($reference->preloadedAssets())
        ->and($hit->preloadedAssets())->toBe($reference->preloadedAssets())
        ->and(json_encode($hit->preloadedAssets()))->not->toContain('vite-nonce-');

    $other = ($this->make)(MemoizedVite::class, 'n2');
    $other($entries);
    expect(json_encode($other->preloadedAssets()))->toContain('n2')->not->toContain('n1');
});

it('keeps entrypoint lists apart and invalidates on a changed manifest', function () use ($entries): void {
    $memo = ($this->make)(MemoizedVite::class, 'n');
    $a = $memo($entries)->toHtml();
    $b = $memo(['resources/js/app.ts'])->toHtml();

    expect($a)->not->toBe($b)->and(MemoizedVite::memoSize())->toBe(2);

    File::put(public_path($this->dir.'/manifest.json'), json_encode([
        'resources/js/app.ts' => ['file' => 'assets/app-v2.js', 'src' => 'resources/js/app.ts', 'isEntry' => true],
    ]));
    touch(public_path($this->dir.'/manifest.json'), time() + 10);

    $after = $memo(['resources/js/app.ts'])->toHtml();
    expect($after)->toContain('app-v2.js')->not->toContain('shared.js')
        ->and(MemoizedVite::memoSize())->toBe(3);
});

it('bypasses the memo in hot mode', function () use ($entries): void {
    File::put(public_path($this->dir.'/hot'), 'http://localhost:5173');
    $memo = ($this->make)(MemoizedVite::class, 'n');
    $memo($entries);

    expect(MemoizedVite::memoSize())->toBe(0);
});

it('falls through to the parent when the manifest is missing', function (): void {
    File::delete(public_path($this->dir.'/manifest.json'));
    $memo = ($this->make)(MemoizedVite::class, 'n');

    expect(fn () => $memo(['resources/js/app.ts']))->toThrow(ViteManifestNotFoundException::class)
        ->and(MemoizedVite::memoSize())->toBe(0);
});

it('is bypassed when a prefetch strategy or attribute resolver is configured', function () use ($entries): void {
    $prefetch = ($this->make)(MemoizedVite::class, 'n');
    $prefetch->useWaterfallPrefetching();
    $prefetch($entries);

    $resolver = ($this->make)(MemoizedVite::class, 'n');
    $resolver->useScriptTagAttributes(['data-x' => 'y']);
    $resolver($entries);

    expect(MemoizedVite::memoSize())->toBe(0);
});

it('keeps at most 128 entries, oldest first', function (): void {
    $memo = ($this->make)(MemoizedVite::class, 'n');

    // distinct lists: repeat the entrypoint i times
    MemoizedVite::flushMemo();
    foreach (range(1, 129) as $i) {
        $memo(array_fill(0, $i, 'resources/js/app.ts'));
    }

    expect(MemoizedVite::memoSize())->toBe(128);
});
