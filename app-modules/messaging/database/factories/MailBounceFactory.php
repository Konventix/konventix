<?php

declare(strict_types=1);

namespace Konventix\Messaging\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Messaging\Models\MailBounce;

/**
 * @extends Factory<MailBounce>
 */
class MailBounceFactory extends Factory
{
    /** @var class-string<MailBounce> */
    protected $model = MailBounce::class;

    /**
     * No `brand_id` here on purpose: BelongsToBrand stamps it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'message_id' => (string) Str::ulid(),
            'recipient_id' => null,
            'address' => fake()->safeEmail(),
            'kind' => 'hard',
            'status_code' => '5.1.1',
            'source' => 'dsn',
            'diagnostic' => 'smtp; 550 5.1.1 <user@example.test>: Recipient address rejected: User unknown',
            'mailbox' => 'operator',
            'bounce_key' => hash('sha256', (string) Str::ulid()),
            'suppression_id' => null,
            'received_at' => now(),
        ];
    }

    public function soft(): static
    {
        return $this->state(fn (): array => [
            'kind' => 'soft',
            'status_code' => '4.2.2',
            'diagnostic' => 'smtp; 452 4.2.2 Mailbox full',
        ]);
    }
}
