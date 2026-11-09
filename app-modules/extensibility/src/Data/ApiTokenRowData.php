<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Data;

use Illuminate\Support\Facades\DB;
use Konventix\Extensibility\Models\ApiToken;
use Konventix\Extensibility\Money\ApiTokenMoneyLimit;
use Konventix\Platform\Money\Cents;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the token console. Deliberately carries no hash: the secret is
 * shown once at issue time and never again (ADR-0073).
 */
#[TypeScript]
final class ApiTokenRowData extends Data
{
    /**
     * @param  list<string>  $roles  role names
     * @param  list<string>  $roleIds
     * @param  list<ApiTokenMoneyMovementData>  $unclearMovements  movements in the window whose outcome nobody knows (#749)
     * @param  'active'|'expired'|'revoked'  $status
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly array $roles,
        public readonly array $roleIds,
        public readonly ?string $issuedBy,
        public readonly string $createdAt,
        public readonly ?string $expiresAt,
        public readonly ?string $lastUsedAt,
        /** Decimal string, e.g. '50.00' (the browser never computes money). */
        public readonly string $moneyLimit,
        public readonly string $moneyUsed,
        public readonly int $moneyWindowHours,
        #[LiteralTypeScriptType("'active' | 'expired' | 'revoked'")]
        public readonly string $status,
        public readonly array $unclearMovements = [],
    ) {}

    /**
     * @param  iterable<ApiToken>  $tokens
     * @param  array<string, int>  $used  cents used in the money window, by token id
     * @return list<self>
     */
    public static function ofTokens(iterable $tokens, array $used): array
    {
        $rows = [];

        foreach ($tokens as $token) {
            $rows[] = self::ofModel($token, $used[(string) $token->getKey()] ?? 0);
        }

        return $rows;
    }

    public static function ofModel(ApiToken $token, int $moneyUsedCents = 0): self
    {
        // Read the pivot directly: the spatie relation is filtered by the
        // ambient team id, which the console does not set to the operator.
        $roles = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', $token->getMorphClass())
            ->where('model_has_roles.model_id', $token->getKey())
            ->where('model_has_roles.brand_id', $token->operator_id)
            ->orderBy('roles.name')
            ->get(['roles.id', 'roles.name']);

        $issuer = $token->issued_by_user_id === null
            ? null
            : DB::table('users')->where('id', $token->issued_by_user_id)->value('name');

        return new self(
            id: $token->id,
            name: $token->name,
            roles: array_values(array_map(strval(...), $roles->pluck('name')->all())),
            roleIds: array_values(array_map(strval(...), $roles->pluck('id')->all())),
            issuedBy: $issuer === null ? null : (string) $issuer,
            createdAt: $token->created_at?->toIso8601String() ?? '',
            expiresAt: $token->expires_at?->toIso8601String(),
            lastUsedAt: $token->last_used_at?->toIso8601String(),
            moneyLimit: Cents::format((int) $token->money_limit_cents),
            moneyUsed: Cents::format($moneyUsedCents),
            moneyWindowHours: ApiTokenMoneyLimit::WINDOW_HOURS,
            status: match (true) {
                $token->revoked_at !== null => 'revoked',
                ! $token->isUsableAt(now()) => 'expired',
                default => 'active',
            },
            unclearMovements: ApiTokenMoneyLimit::unclearInWindow((string) $token->getKey()),
        );
    }
}
