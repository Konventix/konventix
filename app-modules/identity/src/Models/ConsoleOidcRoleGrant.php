<?php

declare(strict_types=1);

namespace Konventix\Identity\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A role the console's OIDC sign-in granted (#534, ADR-0083). OIDC owns only
 * what it recorded here: a later sign-in revokes a recorded role whose group
 * is gone, and never touches a role somebody assigned by hand.
 *
 * @property string $id
 * @property string $user_id
 * @property string $role_id
 * @property string|null $brand_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ConsoleOidcRoleGrant extends Model
{
    use HasUlids;

    protected $fillable = ['user_id', 'role_id', 'brand_id'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
