<?php

declare(strict_types=1);

namespace Konventix\Identity\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Identity\Models\ConsoleOidcRoleMapping;

/**
 * @extends Factory<ConsoleOidcRoleMapping>
 */
class ConsoleOidcRoleMappingFactory extends Factory
{
    /** @var class-string<ConsoleOidcRoleMapping> */
    protected $model = ConsoleOidcRoleMapping::class;

    /**
     * A mapping onto a role id nobody has — tests pass the real role.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'group' => 'konventix-admins',
            'role_id' => (string) Str::ulid(),
            'brand_id' => null,
        ];
    }
}
