<?php

declare(strict_types=1);

namespace Konventix\Identity\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Konventix\Identity\Models\SocialProviderSetting;

/**
 * The operator's Steam row with every switch inheriting, unless a state says
 * otherwise.
 *
 * @extends Factory<SocialProviderSetting>
 */
class SocialProviderSettingFactory extends Factory
{
    /** @var class-string<SocialProviderSetting> */
    protected $model = SocialProviderSetting::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'brand_id' => null,
            'provider' => 'steam',
            'signup' => null,
            'login' => null,
            'link' => null,
            'client_id' => null,
            'client_secret' => null,
            'api_key' => null,
        ];
    }

    public function forBrand(string $brandId): static
    {
        return $this->state(['brand_id' => $brandId]);
    }

    public function provider(string $provider): static
    {
        return $this->state(['provider' => $provider]);
    }
}
