<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

// `down` writes storage/framework/down, which every parallel test worker
// shares: another worker's request would meet the maintenance page (#527).
// The array driver keeps the state inside this test's application.
beforeEach(function (): void {
    config(['app.maintenance.driver' => 'array']);
});

afterEach(function (): void {
    Artisan::call('up');
});

it('serves the Konventix maintenance page with Retry-After while the app is down', function (): void {
    Artisan::call('down', ['--retry' => 60]);

    expect(file_exists(storage_path('framework/down')))->toBeFalse();

    $this->get('/')
        ->assertStatus(503)
        ->assertHeader('Retry-After', '60')
        ->assertSee('Wartungsarbeiten')
        ->assertSee('We are doing maintenance');
});

it('keeps the health endpoint answering while the app is down', function (): void {
    Artisan::call('down');

    $this->get('/up')->assertOk();
});

it('prerenders the page without a database or brand', function (): void {
    $html = view('errors.503')->render();

    expect($html)
        ->toContain('<html lang="de">')
        ->not->toContain('<script')
        ->not->toContain('rel="stylesheet"')
        ->not->toContain('/build/');
});
