<?php

declare(strict_types=1);

namespace Konventix\Identity\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Identity\Database\Factories\ConsoleOidcRoleMappingFactory;

/**
 * One line of the console's group → role mapping (#534, ADR-0083): everyone
 * the identity provider puts in `group` gets the console role `role_id`.
 * `brand_id` is the role's brand, null for an operator role — derived from
 * the role when the mapping is saved, never chosen separately. Several rows
 * per group are allowed; the mapping lives only in the database.
 *
 * @property string $id
 * @property string $group
 * @property string $role_id
 * @property string|null $brand_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ConsoleOidcRoleMapping extends Model
{
    /** @use HasFactory<ConsoleOidcRoleMappingFactory> */
    use HasFactory, HasUlids;

    protected $fillable = ['group', 'role_id', 'brand_id'];

    protected static function newFactory(): ConsoleOidcRoleMappingFactory
    {
        return ConsoleOidcRoleMappingFactory::new();
    }
}
