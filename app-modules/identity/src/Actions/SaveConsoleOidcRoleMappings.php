<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Identity\ConsoleSso\ConsoleRoleCatalog;
use Konventix\Identity\Data\ConsoleOidcRoleMappingsData;
use Konventix\Identity\Enums\Permission;
use Konventix\Identity\Models\ConsoleOidcRoleMapping;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\OperatorContext;
use LogicException;

/**
 * Replaces the console's group → role mapping (#534, spec §5). Every role
 * must be one of this operator's or its brands' (R2); the stored `brand_id`
 * is the role's brand, null for an operator role. Duplicates collapse.
 * Audited through `AuditRecorder` with the added and removed lines
 * ("group → role").
 */
final class SaveConsoleOidcRoleMappings implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    public function __construct(
        private readonly ConsoleRoleCatalog $catalog,
        private readonly OperatorContext $operators,
        private readonly AuditRecorder $audit,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageConsoleSso;
    }

    /**
     * A mapping hands out console roles, so it needs what handing a role to
     * a person by hand needs (`platform.manage-roles`, a foreign capability
     * string by the cross-module rule) on top of the console sign-in
     * capability. Otherwise `identity.manage-console-sso` alone would be a
     * way to give oneself any role.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->can('platform.manage-roles');
    }

    /**
     * @return array{added: int, removed: int}
     *
     * @throws ValidationException
     */
    public function handle(ConsoleOidcRoleMappingsData $data): array
    {
        $operator = $this->operators->current() ?? throw new LogicException('The group mapping is saved on the console host only.');
        $operatorId = (string) $operator->getKey();
        $roles = $this->catalog->rolesQuery($operator)->get()->keyBy(fn (Role $role): string => (string) $role->getKey());

        /** @var array<string, array{group: string, role_id: string, brand_id: string|null}> $wanted */
        $wanted = [];

        foreach ($data->mappings as $index => $line) {
            $group = trim($line->group);
            $role = $roles->get($line->roleId);

            if ($group === '') {
                throw ValidationException::withMessages(["mappings.{$index}.group" => [__('Enter the group name the identity provider sends.')]]);
            }

            if (! $role instanceof Role) {
                throw ValidationException::withMessages(["mappings.{$index}.roleId" => [__('This role cannot be granted from the console.')]]);
            }

            $team = (string) $role->getAttribute('brand_id');
            $wanted[$group.'|'.$line->roleId] = [
                'group' => $group,
                'role_id' => $line->roleId,
                'brand_id' => $team === $operatorId ? null : $team,
            ];
        }

        $this->guardRolesHeld($wanted, $roles);

        $label = fn (string $group, string $roleId): string => $group.' → '.(string) ($roles->get($roleId)->name ?? $roleId);

        [$added, $removed] = DB::transaction(function () use ($wanted, $label): array {
            $existing = ConsoleOidcRoleMapping::query()->lockForUpdate()->get()
                ->keyBy(fn (ConsoleOidcRoleMapping $mapping): string => $mapping->group.'|'.$mapping->role_id);

            $removed = [];

            foreach ($existing as $key => $mapping) {
                if (! array_key_exists((string) $key, $wanted)) {
                    $removed[] = $label($mapping->group, $mapping->role_id);
                    $mapping->delete();
                }
            }

            $added = [];

            foreach ($wanted as $key => $line) {
                if (! $existing->has($key)) {
                    ConsoleOidcRoleMapping::query()->create($line);
                    $added[] = $label($line['group'], $line['role_id']);
                }
            }

            return [$added, $removed];
        });

        if ($added !== [] || $removed !== []) {
            $this->audit->record(action: 'identity.console-sso.mappings-saved', context: [
                'added' => $added === [] ? null : implode('; ', $added),
                'removed' => $removed === [] ? null : implode('; ', $removed),
            ]);
        }

        return ['added' => count($added), 'removed' => count($removed)];
    }

    /**
     * @param  array<string, array{group: string, role_id: string, brand_id: string|null}>  $wanted
     * @param  Collection<string, Role>  $roles
     *
     * @throws ValidationException
     */
    private function guardRolesHeld(array $wanted, Collection $roles): void
    {
        $actor = app(ActorContext::class)->current();

        if ($actor === null || $actor->type === ActorType::System) {
            return;
        }

        $stored = ConsoleOidcRoleMapping::query()->get()
            ->mapWithKeys(fn (ConsoleOidcRoleMapping $mapping): array => [$mapping->group.'|'.$mapping->role_id => true]);

        $notHeldOf = fn (?Role $role): array => array_values(array_filter(
            array_map('strval', $role?->permissions()->pluck('name')->all() ?? []),
            fn (string $name): bool => ! $actor->can($name),
        ));

        foreach ($wanted as $key => $line) {
            if ($stored->has($key)) {
                continue;
            }

            $notHeld = $notHeldOf($roles->get($line['role_id']));

            if ($notHeld !== []) {
                throw ValidationException::withMessages(['mappings' => [__('You can only map a role whose capabilities you hold yourself: :capabilities', ['capabilities' => implode(', ', $notHeld)])]]);
            }
        }

        // The same rule turned around (R1): a line for a role the actor could not
        // assign is not theirs to remove either.
        foreach (ConsoleOidcRoleMapping::query()->get() as $mapping) {
            if (array_key_exists($mapping->group.'|'.$mapping->role_id, $wanted)) {
                continue;
            }

            $notHeld = $notHeldOf($roles->get($mapping->role_id) ?? Role::query()->find($mapping->role_id));

            if ($notHeld !== []) {
                throw ValidationException::withMessages(['mappings' => [__('You can only remove a mapping for a role whose capabilities you hold yourself: :capabilities', ['capabilities' => implode(', ', $notHeld)])]]);
            }
        }
    }
}
