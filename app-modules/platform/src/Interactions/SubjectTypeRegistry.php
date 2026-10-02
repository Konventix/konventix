<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

use InvalidArgumentException;
use Konventix\Platform\Modules\ModuleGate;

/**
 * Every module's subject types, registered at boot through
 * `ModuleServiceProvider::registerSubjectTypes()` (ADR-0003 pattern). A
 * singleton that holds no request state; the module gate is asked per call
 * with an explicit brand, never captured (`.ai/rules/providers.md`).
 */
final class SubjectTypeRegistry
{
    /** @var array<string, SubjectType> */
    private array $types = [];

    public function register(SubjectType $type): void
    {
        $key = $type->module().'/'.$type->type();

        if (isset($this->types[$key])) {
            throw new InvalidArgumentException("Subject type [{$key}] is already registered.");
        }

        $this->types[$key] = $type;
    }

    public function find(string $module, string $type): ?SubjectType
    {
        return $this->types[$module.'/'.$type] ?? null;
    }

    /**
     * The type, or null when nobody registered it or its module is off for
     * the brand — both read as "unknown" (spec §3: 404 on every endpoint).
     */
    public function forBrand(string $module, string $type, string $brandId): ?SubjectType
    {
        $found = $this->find($module, $type);

        if ($found === null || ! app(ModuleGate::class)->isActiveForBrand($module, $brandId)) {
            return null;
        }

        return $found;
    }
}
