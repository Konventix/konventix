<?php

declare(strict_types=1);

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

it('merges the module summaries for a brand', function (): void {
    [$operator, , $secret] = apiTokenFor(['platform.import-data']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    $this->getJson(apiUrl('brands/sxlan/imports/summary?since=2026-10-01T00:00:00Z'), apiHeaders($secret))
        ->assertOk()
        ->assertJsonStructure(['data' => ['messages' => ['queuedSince', 'suppressedImport']]]);
});

it('needs the import capability', function (): void {
    [$operator, , $secret] = apiTokenFor(['platform.view-brands']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    $this->getJson(apiUrl('brands/sxlan/imports/summary?since=2026-10-01T00:00:00Z'), apiHeaders($secret))
        ->assertStatus(403)->assertJsonPath('code', 'forbidden');
});

it('answers 404 for an unknown brand slug', function (): void {
    [, , $secret] = apiTokenFor(['platform.import-data']);

    $this->getJson(apiUrl('brands/nope/imports/summary'), apiHeaders($secret))
        ->assertNotFound()->assertJsonPath('code', 'not_found');
});

it('answers 404 for a brand of another operator', function (): void {
    [, , $secret] = apiTokenFor(['platform.import-data']);
    $other = Operator::factory()->create();
    Brand::factory()->create(['operator_id' => $other->getKey(), 'slug' => 'foreign']);

    $this->getJson(apiUrl('brands/foreign/imports/summary'), apiHeaders($secret))
        ->assertNotFound()->assertJsonPath('code', 'not_found');
});

it('refuses an unparsable since with 422', function (): void {
    [$operator, , $secret] = apiTokenFor(['platform.import-data']);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    $this->getJson(apiUrl('brands/sxlan/imports/summary?since=yesterday-ish'), apiHeaders($secret))
        ->assertStatus(422)->assertJsonPath('code', 'validation_failed');
});
