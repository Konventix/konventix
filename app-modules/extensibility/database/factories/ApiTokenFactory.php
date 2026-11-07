<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Platform\Models\Operator;

/** @extends Factory<ApiToken> */
class ApiTokenFactory extends Factory
{
    protected $model = ApiToken::class;

    public function definition(): array
    {
        return [
            'operator_id' => fn () => Operator::query()->orderBy('created_at')->value('id') ?? Operator::factory(),
            'name' => 'token-'.$this->faker->unique()->word(),
            'issued_by_user_id' => fn () => (string) Str::ulid(),
            'expires_at' => now()->addDays(30),
            'money_limit_cents' => 0,
        ];
    }

    public function withSecret(string $secret): static
    {
        return $this->afterMaking(fn (ApiToken $token) => $token->forceFill(['token_hash' => ApiToken::hashSecret($secret)]));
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
