<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Models;

use Carbon\CarbonInterface;
use Illuminate\Auth\Authenticatable as AuthenticatableTrait;
use Illuminate\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\Access\Authorizable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Konventix\Extensibility\Database\Factories\ApiTokenFactory;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\ActsOnBehalfOfUser;
use SensitiveParameter;
use Spatie\Permission\Traits\HasRoles;

/**
 * A token of the automation API (ADR-0073): its own principal, holding roles
 * through the same role system as users (guard `web`, team = operator), so
 * every capability check answers for it exactly as for a user with those
 * roles. It acts as itself; the issuer is recorded, not impersonated.
 *
 * @property string $id
 * @property string $operator_id
 * @property string $name
 * @property string|null $token_hash
 * @property int $money_limit_cents
 * @property string|null $issued_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $last_used_at
 * @property Carbon|null $revoked_at
 * @property string|null $revoked_by_user_id
 */
class ApiToken extends Model implements ActsOnBehalfOfUser, Authenticatable, AuthorizableContract
{
    use AuthenticatableTrait, Authorizable, HasRoles;

    /** @use HasFactory<ApiTokenFactory> */
    use HasFactory, HasUlids;

    public const string SECRET_PREFIX = 'kvx_';

    protected string $guard_name = 'web';

    protected $fillable = ['operator_id', 'name', 'issued_by_user_id', 'expires_at'];

    protected $hidden = ['token_hash'];

    public static function newSecret(): string
    {
        return self::SECRET_PREFIX.Str::random(48);
    }

    public static function hashSecret(#[SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }

    public function isUsableAt(CarbonInterface $at): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->greaterThan($at));
    }

    public function actorType(): ActorType
    {
        return ActorType::ApiToken;
    }

    public function onBehalfOfUserId(): ?string
    {
        return $this->issued_by_user_id;
    }

    public function actorLabel(): string
    {
        return $this->name;
    }

    public function getRememberTokenName(): ?string
    {
        return null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'money_limit_cents' => 'integer',
        ];
    }

    protected static function newFactory(): ApiTokenFactory
    {
        return ApiTokenFactory::new();
    }
}
