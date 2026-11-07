<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Models\Consent;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One agreement on the account's privacy page. Instants carry their offset: an
 * offsetless string is parsed by the browser as local time and the viewer's
 * zone is then applied a second time (#243 review finding 3).
 *
 * `required`: withdrawing a required text's consent means being asked again.
 * `selfServiceWithdrawal`: Art. 7(3) only applies where the basis really is
 * consent (ADR-0050 section 7); everywhere else the button files a request.
 */
#[TypeScript]
final class MyConsentData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $policyName,
        public readonly string $policySlug,
        public readonly string $version,
        public readonly string $grantedAt,
        public readonly ?string $withdrawnAt,
        public readonly string $captureContext,
        public readonly bool $required,
        public readonly bool $selfServiceWithdrawal,
        public readonly bool $withdrawalPending,
    ) {}

    /**
     * @param  iterable<Consent>  $consents
     * @param  array<int, mixed>  $pendingWithdrawalConsentIds
     * @return list<array<string, mixed>>
     */
    public static function ofConsents(iterable $consents, array $pendingWithdrawalConsentIds): array
    {
        $rows = [];

        foreach ($consents as $consent) {
            $rows[] = (new self(
                (string) $consent->getKey(),
                $consent->policyVersion->policy->name,
                $consent->policyVersion->policy->slug,
                $consent->policyVersion->version,
                $consent->granted_at->toIso8601String(),
                $consent->withdrawn_at?->toIso8601String(),
                $consent->capture_context,
                // Withdrawing a required policy's consent means being asked
                // again; for a bound text that is the next act it binds to,
                // so this stays binding-blind.
                $consent->policyVersion->requires_consent
                    && $consent->policyVersion->state === PolicyVersionState::Published,
                $consent->policyVersion->lawful_basis->allowsSelfServiceWithdrawal(),
                in_array($consent->getKey(), $pendingWithdrawalConsentIds, true),
            ))->toArray();
        }

        return $rows;
    }
}
