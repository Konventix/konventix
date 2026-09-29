<?php

declare(strict_types=1);

use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\Vite as ViteFacade;

/**
 * The `Link` preload header lists every chunk a page imports. The console
 * pages import close to 300 chunks, which put the header past the ingress
 * controller's 32k `proxy-buffer-size`: nginx answered the Competition board
 * with a 502 ("upstream sent too big header"). The HTML still carries every
 * `modulepreload` tag, so the header only needs the first chunks.
 */
it('caps the preload Link header so it fits the ingress header buffer', function (): void {
    $this->withBrand();

    $this->app->instance(Vite::class, new class extends Vite
    {
        public function preloadedAssets()
        {
            return collect(range(1, 300))
                ->mapWithKeys(fn (int $i): array => [
                    "https://admin.example.test/build/assets/Chunk{$i}-AbCdEf12.js" => ['rel="modulepreload"', 'crossorigin="anonymous"'],
                ])
                ->all();
        }
    });
    ViteFacade::clearResolvedInstance(Vite::class);

    $link = $this->get('/')->assertOk()->headers->get('Link');

    expect(substr_count((string) $link, 'rel="modulepreload"'))->toBe(100)
        ->and(strlen((string) $link))->toBeLessThan(16 * 1024);
});
