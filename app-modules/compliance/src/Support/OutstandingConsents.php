<?php

declare(strict_types=1);

namespace Konventix\Compliance\Support;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Konventix\Compliance\Bindings\BindingContext;
use Konventix\Compliance\Bindings\PolicyResolver;
use Konventix\Compliance\Enums\LawfulBasis;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Models\Scopes\BrandScope;

/**
 * Which policy versions a subject still owes agreement to, for the brand the
 * request is resolved into.
 *
 * One query shared by the three places that must agree on the answer: the
 * `require-consent` middleware that blocks, the page that asks, and the
 * privacy settings page that explains. Two implementations of "outstanding"
 * would eventually disagree, and the failure mode is either a redirect loop
 * or an unenforced legal requirement.
 *
 * Since GitLab #76 the answer spans two scopes: the brand's own policies and
 * the operator-wide ones it inherits, with a brand's own row shadowing the
 * operator's under the same slug (`Policy::resolvedFor()`). That is why every
 * query here escapes `BrandScope` explicitly and then filters by the resolved
 * policy set instead — an operator-wide row carries no `brand_id` at all and
 * is invisible to the scoped query (ADR-0010).
 *
 * "Outstanding" means: the currently published version of a policy the brand
 * reads that has no binding for it (ADR-0066 — a bound text belongs to the
 * act it binds to, not to signup or login, GitLab #380), which requires
 * consent, whose effective date has arrived, and for which the subject
 * holds no consent that has not been withdrawn. A withdrawn consent
 * therefore makes the policy outstanding again — which is the point of a
 * required policy, and why the settings page warns before withdrawing one.
 */
final class OutstandingConsents
{
    /**
     * @return Collection<int, PolicyVersion>
     */
    public function forSubject(string $subjectId): Collection
    {
        $required = $this->requiredVersions();

        if ($required === null) {
            return new Collection;
        }

        return $required
            ->whereNotIn('id', $this->consentedVersionIds($subjectId))
            // The relation load escapes the scope too: an operator-wide
            // version's policy row has a null `brand_id`, so the scoped
            // eager load would hand the page a null policy to name
            // (.ai/rules/app-modules-src.md).
            ->with(['policy' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->orderBy('created_at')
            ->get();
    }

    /**
     * `forSubject()` widened by the contract texts one act still owes
     * agreement to (GitLab #380) — what the interstitial lists when the
     * `require-contract-consent` gate was raised with an act's binding
     * context (`EnsureContractConsent::parkedContext()`).
     *
     * The gate's own question is the OR of the two halves, so the page lists
     * their union: a gate that redirects on something the page does not show
     * is a loop with nothing to accept. Without a context this is
     * `forSubject()` exactly. The unbound texts lead, in `forSubject()`'s
     * order; the act's bound ones follow in the resolver's.
     *
     * @return Collection<int, PolicyVersion>
     */
    public function forSubjectAndAct(string $subjectId, ?BindingContext $context): Collection
    {
        $versions = $this->forSubject($subjectId);

        if ($context === null) {
            return $versions;
        }

        $listed = array_map(strval(...), $versions->modelKeys());
        $actIds = [];

        foreach (app(PolicyResolver::class)->outstandingContractTextsFor($subjectId, $context) as $text) {
            if (! in_array($text->versionId, $listed, true)) {
                $actIds[] = $text->versionId;
            }
        }

        if ($actIds === []) {
            return $versions;
        }

        $byId = PolicyVersion::withoutBrandScope()
            ->whereIn('id', $actIds)
            // Escapes the scope for the reason `forSubject()` gives.
            ->with(['policy' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->get()
            ->keyBy(fn (PolicyVersion $version): string => (string) $version->getKey());

        foreach ($actIds as $id) {
            $version = $byId->get($id);

            if ($version !== null) {
                $versions->push($version);
            }
        }

        return $versions;
    }

    /**
     * The versions a new account must agree to at signup (#350): everything
     * `forSubject()` would call outstanding for a subject who has agreed to
     * nothing — so a signup that ticks each one leaves nothing outstanding
     * for any gate.
     *
     * Empty without a brand, like every other answer here; signup always
     * runs inside one.
     *
     * @return Collection<int, PolicyVersion>
     */
    public function requiredForSignup(): Collection
    {
        $required = $this->requiredVersions();

        if ($required === null) {
            return new Collection;
        }

        return $required
            // Escapes the scope for the reason `forSubject()` gives.
            ->with(['policy' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)])
            ->orderBy('created_at')
            ->get();
    }

    public function subjectHasOutstanding(string $subjectId): bool
    {
        return $this->memoised('any', $subjectId, function () use ($subjectId): bool {
            $required = $this->requiredVersions();

            return $required !== null && $required->whereNotIn('id', $this->consentedVersionIds($subjectId))->exists();
        });
    }

    /**
     * The answer is live state, remembered for this request only: the gates
     * (`require-consent`, `require-contract-consent`, the checkout slot) ask
     * the same question of the same subject in one request.
     * `InvalidatePolicyCache` drops it on any Consent, Policy, PolicyVersion
     * or PolicyBinding write; the timestamp in the key covers the clock moving
     * an `effective_at` into the past. No brand, no answer, as before.
     *
     * @param  Closure(): bool  $compute
     */
    private function memoised(string $kind, string $subjectId, Closure $compute): bool
    {
        $brandId = app(BrandContext::class)->id();

        if ($brandId === null) {
            return false;
        }

        return app(RequestMemo::class)->remember(
            "compliance.outstanding.{$kind}.{$brandId}.{$subjectId}.".now()->getTimestamp(),
            $compute,
        );
    }

    /**
     * The same question narrowed to the texts the sale itself rests on
     * (`LawfulBasis::Contract`) — what the login and checkout gates ask
     * (GitLab #205, operator decision of 08.09.2026).
     *
     * "Outstanding" is `requiredVersions()` plus `lawful_basis = contract`:
     * the currently published version of a policy this brand reads, which
     * requires consent, whose effective date has arrived, whose basis is
     * the contract, and for which the subject holds no consent that has not
     * been withdrawn.
     *
     * Consent is recorded against a *version* id, and
     * `PublishPolicyVersion` keeps at most one published effective version
     * per policy — so publishing a new version of a contract text makes
     * exactly that one version outstanding, the next login or checkout asks
     * once, and the row `ConsentController::store()` writes for it silences
     * both gates together. Neither gate can therefore ask twice for the
     * same version, and neither can miss a new one.
     *
     * The wider `subjectHasOutstanding()` stays what the `require-consent`
     * route gate asks: a consent-based required text still blocks the
     * routes that opt into it, it just does not stand between someone and
     * their own account.
     */
    public function subjectHasOutstandingContract(string $subjectId): bool
    {
        return $this->memoised('contract', $subjectId, function () use ($subjectId): bool {
            $required = $this->requiredVersions();

            return $required !== null && $required
                ->where('lawful_basis', LawfulBasis::Contract)
                ->whereNotIn('id', $this->consentedVersionIds($subjectId))
                ->exists();
        });
    }

    /**
     * The version ids this subject holds a live consent for.
     *
     * The same fact `consentedVersionIds()` expresses as a subquery, read out
     * as a list instead — for the one caller that has already resolved its
     * own candidate set and only needs to subtract
     * (`Bindings\PolicyResolver::outstandingContractFor()`). Kept here rather
     * than re-queried there so "still owes agreement" stays one definition:
     * a consent that has been withdrawn does not count.
     *
     * @return list<string>
     */
    public function consentedVersionIdsFor(string $subjectId): array
    {
        return array_values(array_map(strval(...), $this->consentedVersionIds($subjectId)->pluck('policy_version_id')->all()));
    }

    /**
     * The published, effective, consent-requiring versions of the unbound
     * policies this brand reads (see `unboundPolicyIds()`) — or null when no
     * brand is resolved at all (a console command, a queued job without
     * brand context). Refusing to answer is the safe default: "nothing is
     * outstanding" and "we cannot tell" are different facts, and only the
     * caller knows which one is survivable.
     *
     * @return Builder<PolicyVersion>|null
     */
    private function requiredVersions(): ?Builder
    {
        // Resolved at call time, never constructor-injected: BrandContext is
        // a *scoped* binding, and this service is reached from places that
        // may outlive one request under Octane (.ai/rules/listeners.md).
        $brandId = app(BrandContext::class)->id();

        if ($brandId === null) {
            return null;
        }

        $policyIds = $this->unboundPolicyIds($brandId);

        return PolicyVersion::withoutBrandScope()
            ->whereIn('policy_id', $policyIds)
            ->where('state', PolicyVersionState::Published)
            ->where('requires_consent', true)
            ->where('effective_at', '<=', now());
    }

    /**
     * The ids of the policies this brand reads that carry no binding for it
     * (GitLab #380).
     *
     * Signup, the login gate and the route gate have no act to name beyond
     * the brand — in `PolicyResolver` terms a `BindingContext::forBrand()`.
     * By its matching rule (D-CPL-03) a policy with any binding can never
     * match such a context (a bound kind the context carries nothing for
     * cannot match), and a policy without bindings always does. A text bound
     * to a settlement provider or an event is for that checkout, so asking
     * every account for it at signup or login would demand agreement to
     * something that does not apply to them; it stays the checkout's to ask
     * (`PolicyResolver::textsFor()`).
     *
     * Bindings are read the way the resolver reads them
     * (`PolicyBinding::forPolicies()`): the brand's own plus the operator's
     * null-brand ones, never another brand's — so an operator-wide text that
     * only a different brand narrowed is still unbound here. There is no
     * special case for any slug: an unbound `terms` is asked at signup.
     *
     * @return list<string>
     */
    public function unboundPolicyIds(string $brandId): array
    {
        return app(BrandPolicies::class)->unboundIds($brandId);
    }

    /**
     * @return Builder<Consent>
     */
    private function consentedVersionIds(string $subjectId)
    {
        return Consent::query()
            ->where('subject_id', $subjectId)
            ->whereNull('withdrawn_at')
            ->select('policy_version_id');
    }
}
