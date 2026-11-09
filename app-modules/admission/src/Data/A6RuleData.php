<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Labels\BadgePolicy;
use Konventix\Admission\Models\BadgeRule;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One level's answer about the A6 badge (#759, D-BDG-15, D-BDG-16): whether it
 * is handed out and by which routes. Null inherits; an empty list of routes is
 * a real answer ("by none"). The routes are `download`, `entrance` and
 * `batch`; the console's single print needs no rule (D-BDG-26).
 */
#[TypeScript]
final class A6RuleData extends Data
{
    /**
     * @param  list<string>|null  $routes
     */
    public function __construct(
        public readonly ?bool $enabled = null,
        public readonly ?array $routes = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rulesFor(string $prefix): array
    {
        return [
            $prefix.'.enabled' => ['nullable', 'boolean'],
            $prefix.'.routes' => ['nullable', 'array'],
            $prefix.'.routes.*' => ['string', 'in:'.implode(',', BadgePolicy::A6_ROUTES)],
        ];
    }

    /**
     * @return list<string>|null
     */
    public function cleanRoutes(): ?array
    {
        return $this->routes === null ? null : array_values(array_intersect(BadgePolicy::A6_ROUTES, $this->routes));
    }

    public function isEmpty(): bool
    {
        return $this->enabled === null && $this->routes === null;
    }

    public static function ofRule(?BadgeRule $rule): self
    {
        return new self($rule?->a6_enabled, $rule?->a6_routes);
    }
}
