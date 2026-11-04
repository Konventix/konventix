<?php

declare(strict_types=1);

namespace Konventix\Admission\Database\Factories;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Admission\Models\LabelStation;

/**
 * @extends Factory<LabelStation>
 */
class LabelStationFactory extends Factory
{
    /** Plaintext of the token most recently generated, for tests only. */
    public static ?string $lastPlainToken = null;

    /** @var class-string<LabelStation> */
    protected $model = LabelStation::class;

    /**
     * No `brand_id` on purpose: BelongsToBrand stamps it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $plain = LabelStation::TOKEN_PREFIX.Str::random(48);
        self::$lastPlainToken = $plain;

        return [
            'event_id' => (string) Str::ulid(),
            'checkpoint_id' => null,
            'label' => 'Einlass Nord',
            'token_hash' => LabelStation::hashToken($plain),
            'rotate' => 90,
            'print_on_check_in' => true,
            'last_seen_at' => null,
            'revoked_at' => null,
            'expires_at' => now()->addDay(),
            'created_by_user_id' => null,
        ];
    }

    public function withToken(string $plainToken): static
    {
        return $this->state(fn (array $attributes): array => [
            'token_hash' => LabelStation::hashToken($plainToken),
        ]);
    }

    public function revoked(): static
    {
        return $this->state(fn (array $attributes): array => ['revoked_at' => now()]);
    }

    public function expiresAt(CarbonInterface $at): static
    {
        return $this->state(fn (array $attributes): array => ['expires_at' => $at]);
    }
}
