<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Illuminate\Validation\Rule;
use Konventix\Identity\Social\SocialProvider;
use Konventix\Identity\Social\SocialProviderRegistry;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The brand card's one form (#533): per provider the brand's three switches,
 * null = like the operator. Providers are validated against the registry.
 */
#[TypeScript]
final class SaveBrandSocialProviderOverridesData extends Data
{
    /**
     * @param  array<int, array{provider: string, signup: bool|null, login: bool|null, link: bool|null}>  $overrides
     */
    public function __construct(
        #[LiteralTypeScriptType('Array<{ provider: string; signup: boolean | null; login: boolean | null; link: boolean | null }>')]
        public readonly array $overrides = [],
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        $providers = array_map(
            static fn (SocialProvider $provider): string => $provider->key(),
            app(SocialProviderRegistry::class)->all(),
        );

        return [
            'overrides' => ['present', 'array'],
            'overrides.*.provider' => ['required', 'string', 'distinct', Rule::in($providers)],
            'overrides.*.signup' => ['present', 'nullable', 'boolean'],
            'overrides.*.login' => ['present', 'nullable', 'boolean'],
            'overrides.*.link' => ['present', 'nullable', 'boolean'],
        ];
    }

    /**
     * The validated rows with real booleans (a form may send 0/1).
     *
     * @return list<array{provider: string, signup: bool|null, login: bool|null, link: bool|null}>
     */
    public function rows(): array
    {
        $flag = static fn (mixed $value): ?bool => $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        return array_values(array_map(
            static fn (array $row): array => [
                'provider' => (string) $row['provider'],
                'signup' => $flag($row['signup'] ?? null),
                'login' => $flag($row['login'] ?? null),
                'link' => $flag($row['link'] ?? null),
            ],
            $this->overrides,
        ));
    }
}
