<?php

declare(strict_types=1);

namespace Konventix\Platform\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * @extends Factory<Brand>
 */
class BrandFactory extends Factory
{
    /** @var class-string<Brand> */
    protected $model = Brand::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            // Fixed per brand (decision log Round 6, D-BATCH).
            'currency' => 'EUR',
            'theme_tokens' => [],
            // `brands.operator_id` is NOT NULL, so every brand needs one.
            // Reuses the oldest operator that already exists rather than
            // minting one per brand: the instance runs as a single operator
            // (ADR-0001), and a fixture that quietly produced several would
            // make single-operator assumptions look wrong in tests that never
            // asked for a second. `->for($operator)` still overrides this.
            // The order is pinned (like the tests' `instanceOperator()`): an
            // unordered pick follows Postgres row order, which flipped between
            // the baseline and a test's own operator (#526, #602).
            'operator_id' => Operator::query()->orderBy('created_at')->orderBy('id')->value('id') ?? Operator::factory(),
            // Also set by the model's `creating` hook; stated here so factory
            // use under WithoutModelEvents still yields broadcastable brands.
            'reverb_app_key' => Str::random(40),
            'reverb_app_secret' => Str::random(40),
        ];
    }

    /**
     * Give the brand a host, so it can be resolved by ResolveBrand.
     */
    public function withDomain(string $host): static
    {
        return $this->afterCreating(function (Brand $brand) use ($host): void {
            $brand->domains()->create(['host' => $host, 'is_primary' => true]);
        });
    }
}
