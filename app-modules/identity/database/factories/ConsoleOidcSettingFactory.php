<?php

declare(strict_types=1);

namespace Konventix\Identity\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Konventix\Identity\Models\ConsoleOidcSetting;

/**
 * @extends Factory<ConsoleOidcSetting>
 */
class ConsoleOidcSettingFactory extends Factory
{
    /** @var class-string<ConsoleOidcSetting> */
    protected $model = ConsoleOidcSetting::class;

    /**
     * Everything null: a row that overrides nothing, so a test states exactly
     * the overrides it means.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'enabled' => null,
            'enforce' => null,
            'issuer' => null,
            'client_id' => null,
            'client_secret' => null,
            'scopes' => null,
            'button_label' => null,
            'groups_claim' => null,
        ];
    }
}
