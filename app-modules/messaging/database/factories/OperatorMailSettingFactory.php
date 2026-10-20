<?php

declare(strict_types=1);

namespace Konventix\Messaging\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Konventix\Messaging\Models\OperatorMailSetting;

/**
 * @extends Factory<OperatorMailSetting>
 */
class OperatorMailSettingFactory extends Factory
{
    /** @var class-string<OperatorMailSetting> */
    protected $model = OperatorMailSetting::class;

    /**
     * Every field null: the environment decides until a test says otherwise.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bounce_address' => null,
            'bounce_verp' => null,
            'bounce_imap_host' => null,
            'bounce_imap_port' => null,
            'bounce_imap_encryption' => null,
            'bounce_imap_username' => null,
            'bounce_imap_password' => null,
            'bounce_imap_folder' => null,
        ];
    }
}
