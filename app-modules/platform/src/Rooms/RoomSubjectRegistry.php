<?php

declare(strict_types=1);

namespace Konventix\Platform\Rooms;

use InvalidArgumentException;
use Konventix\Platform\Modules\ModuleGate;

/**
 * One `RoomSubjectType` per kind, registered at boot through
 * `ModuleServiceProvider::registerRoomSubjects()` — the interactions
 * registry's shape (ADR-0076). A singleton holding only boot-time
 * registrations; the module gate is asked per call with an explicit brand,
 * never captured (`.ai/rules/providers.md`).
 */
final class RoomSubjectRegistry
{
    /** @var array<string, RoomSubjectType> */
    private array $types = [];

    public function register(RoomSubjectType $type): void
    {
        $kind = $type->kind()->value;

        if (isset($this->types[$kind])) {
            throw new InvalidArgumentException("Room subject kind [{$kind}] is already registered by [{$this->types[$kind]->module()}].");
        }

        $this->types[$kind] = $type;
    }

    public function find(RoomSubjectKind $kind): ?RoomSubjectType
    {
        return $this->types[$kind->value] ?? null;
    }

    /**
     * The type, or null when nobody registered the kind or its module is off
     * for the brand — both read as "this room does not exist" (#324).
     */
    public function forBrand(RoomSubjectKind $kind, string $brandId): ?RoomSubjectType
    {
        $type = $this->find($kind);

        if ($type === null || ! app(ModuleGate::class)->isActiveForBrand($type->module(), $brandId)) {
            return null;
        }

        return $type;
    }
}
