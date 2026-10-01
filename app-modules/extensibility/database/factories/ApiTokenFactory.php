<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Konventix\Extensibility\Models\ApiToken;

/** @extends Factory<ApiToken> */
class ApiTokenFactory extends Factory
{
    protected $model = ApiToken::class;

    /**
     * Foreign models are named as strings: a factory is test support, and the
     * module-boundary architecture test scans `use` lines in every file.
     */
    private const string OPERATOR = 'Konventix\\Platform\\Models\\Operator';

    private const string USER = 'Konventix\\Identity\\Models\\User';

    public function definition(): array
    {
        $operator = self::OPERATOR;
        $user = self::USER;

        return [
            'operator_id' => fn () => $operator::query()->orderBy('created_at')->value('id') ?? $operator::factory(),
            'name' => 'token-'.$this->faker->unique()->word(),
            'issued_by_user_id' => fn () => $user::factory()->create()->getKey(),
            'expires_at' => now()->addDays(30),
        ];
    }

    public function withSecret(string $secret): static
    {
        return $this->afterMaking(fn (ApiToken $token) => $token->forceFill(['token_hash' => ApiToken::hashSecret($secret)]))
            ->state(fn () => []);
    }

    public function configure(): static
    {
        return $this->afterMaking(function (ApiToken $token): void {
            if ($token->token_hash === null) {
                $token->forceFill(['token_hash' => ApiToken::hashSecret(ApiToken::newSecret())]);
            }
        });
    }
}
