<?php

declare(strict_types=1);

namespace Konventix\Compliance\Support;

use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyBinding;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Caching\RequestMemo;

/**
 * The structural part of "which legal texts does this brand read" (0.24.2
 * B9), cached in the brand's `policies` scope: the resolved policy rows (the
 * brand's own shadowing the operator's, #76) and which of them carry no
 * binding (#380).
 *
 * Only structure lives here. Whether a version is published, effective or
 * requires consent, and whether a subject consented, are read live
 * (`OutstandingConsents`, `PolicyResolver`), spec principle 7. Every Policy,
 * PolicyVersion and PolicyBinding write bumps the scope after commit
 * (`InvalidatePolicyCache`), and a null-brand row bumps every brand.
 *
 * Bound scoped: it keeps a request memo keyed by the brand's cache versions.
 */
final class BrandPolicies
{
    public const string SCOPE = 'policies';

    public const string MEMO_PREFIX = 'compliance.policies.';

    private const int TTL_SECONDS = 600;

    public function __construct(
        private readonly BrandCache $cache,
        private readonly RequestMemo $memo,
    ) {}

    /**
     * @return list<array<string, mixed>> attributes of Policy rows, one per slug
     */
    public function rows(string $brandId): array
    {
        return $this->memo->remember(self::MEMO_PREFIX."rows.{$brandId}.{$this->token($brandId)}", function () use ($brandId): array {
            /** @var array{rows: list<array<string, mixed>>} $cached */
            $cached = $this->cache->rememberIn(
                $brandId,
                self::SCOPE,
                'resolved',
                static fn (): array => ['rows' => Policy::resolvedRows($brandId)],
                self::TTL_SECONDS,
            );

            return $cached['rows'];
        });
    }

    /**
     * @return list<string>
     */
    public function unboundIds(string $brandId): array
    {
        return $this->memo->remember(self::MEMO_PREFIX."unbound.{$brandId}.{$this->token($brandId)}", function () use ($brandId): array {
            /** @var array{ids: list<string>} $cached */
            $cached = $this->cache->rememberIn(
                $brandId,
                self::SCOPE,
                'unbound',
                fn (): array => ['ids' => $this->computeUnbound($brandId)],
                self::TTL_SECONDS,
            );

            return $cached['ids'];
        });
    }

    /**
     * @return list<string>
     */
    private function computeUnbound(string $brandId): array
    {
        $policyIds = array_map(static fn (array $row): string => (string) $row['id'], $this->rows($brandId));

        if ($policyIds === []) {
            return [];
        }

        $bound = PolicyBinding::forPolicies($policyIds, $brandId)
            ->distinct()
            ->pluck('policy_id')
            ->map(strval(...))
            ->all();

        return array_values(array_diff($policyIds, $bound));
    }

    private function token(string $brandId): string
    {
        return $this->cache->version($brandId).'.'.$this->cache->scopeVersion($brandId, self::SCOPE);
    }
}
