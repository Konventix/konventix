<?php

declare(strict_types=1);

namespace Konventix\Compliance\Support;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyBinding;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Targets\TargetDirectory;

/**
 * The policy console's side reads (step-5 R12): handed policies a console
 * Query already proved visible, it reads their versions, agreement counts,
 * bindings and how brands shadow operator texts. Every read escapes
 * `BrandScope` explicitly: the admin host hardens it to zero rows, and an
 * operator-wide text's rows carry no brand (#76).
 */
final class PolicyConsoleReader
{
    /**
     * @param  list<string>  $policyIds
     * @return Collection<string, EloquentCollection<int, PolicyVersion>>
     */
    public function versionsByPolicy(array $policyIds): Collection
    {
        return PolicyVersion::query()->withoutGlobalScope(BrandScope::class)
            ->whereIn('policy_id', $policyIds)
            ->get()
            ->groupBy('policy_id');
    }

    /** @return EloquentCollection<int, PolicyVersion> */
    public function versionsOf(Policy $policy): EloquentCollection
    {
        return $policy->versions()->withoutGlobalScope(BrandScope::class)->orderByDesc('created_at')->get();
    }

    /**
     * Per version, the people holding a live agreement — distinct subjects,
     * not rows: a buyer can hold one row per order (#192).
     *
     * @param  EloquentCollection<int, PolicyVersion>  $versions
     * @return Collection<string, int>
     */
    public function consentCounts(EloquentCollection $versions): Collection
    {
        return Consent::withoutBrandScope()
            ->whereIn('policy_version_id', $versions->pluck('id'))
            ->whereNull('withdrawn_at')
            ->selectRaw('policy_version_id, count(distinct subject_id) as aggregate')
            ->groupBy('policy_version_id')
            ->pluck('aggregate', 'policy_version_id');
    }

    /**
     * @param  list<string>  $policyIds
     * @return list<string>
     */
    public function boundPolicyIds(array $policyIds): array
    {
        return array_values(PolicyBinding::query()->withoutGlobalScope(BrandScope::class)
            ->whereIn('policy_id', $policyIds)
            ->distinct()
            ->pluck('policy_id')
            ->map(strval(...))
            ->all());
    }

    /**
     * Which slugs on this page are operator-wide, and how many brand rows
     * exist per slug — the two numbers the "shadowed" columns are read out
     * of. One query, not one per row.
     *
     * Counted across every brand, not only the ones on this page: the point
     * of the column is that an operator text is *not* what some brand reads,
     * and pagination must not change that answer.
     *
     * @param  Collection<int, Policy>  $policies
     * @return array{operatorSlugs: list<string>, brandCounts: array<string, int>}
     */
    public function shadowCounts(Collection $policies, ConsoleScope $scope): array
    {
        $slugs = $policies->pluck('slug')->unique()->values();

        $rows = Policy::query()->withoutGlobalScope(BrandScope::class)
            ->when(! $scope->allBrandsAllowed(), fn ($query) => $query->where(
                fn ($inner) => $inner->whereNull('brand_id')->orWhereIn('brand_id', $scope->brandIds()),
            ))
            ->whereIn('slug', $slugs)
            ->get(['slug', 'brand_id']);

        return [
            'operatorSlugs' => array_values($rows->whereNull('brand_id')->pluck('slug')->unique()->all()),
            'brandCounts' => $rows->whereNotNull('brand_id')
                ->countBy(fn (Policy $policy): string => $policy->slug)
                ->all(),
        ];
    }

    /**
     * The bindings of one policy, labelled for the console (ADR-0066 §9.2).
     *
     * `withoutBrandScope()` for the two reasons every read here has it: an
     * operator-wide binding carries no `brand_id` at all (#76, D-CPL-05), and
     * the admin host hardens the scope to zero rows (ADR-0029).
     *
     * For an inherited operator-wide text (`$restrictTo` set, a brand user) a
     * binding is shown only when its target is one this user's own brands
     * could bind: the operator-wide text is bound across every brand, and a
     * sibling brand's event or registration type is neither theirs to see
     * nor nameable without leaking it (#370).
     *
     * @return list<array{id: string, kind: string, kindLabel: string, targetKey: string, label: string|null}>
     */
    public function bindings(Policy $policy, TargetDirectory $targets, ?ConsoleScope $restrictTo = null): array
    {
        $visible = null;

        if ($restrictTo !== null) {
            $visible = [];

            foreach ($restrictTo->brands() as $brand) {
                foreach ($targets->optionsFor((string) $brand->getKey()) as $option) {
                    $visible[$option->kind.'|'.$option->id] = true;
                }
            }
        }

        return array_values(PolicyBinding::query()->withoutGlobalScope(BrandScope::class)
            ->where('policy_id', $policy->getKey())
            ->orderBy('kind')
            ->orderBy('created_at')
            ->get()
            ->filter(fn (PolicyBinding $binding): bool => $visible === null
                || isset($visible[$binding->kind->value.'|'.$binding->target_key]))
            ->map(fn (PolicyBinding $binding): array => [
                'id' => (string) $binding->getKey(),
                'kind' => $binding->kind->value,
                'kindLabel' => $binding->kind->label(),
                'targetKey' => $binding->target_key,
                'label' => $targets->labelFor($binding->kind->value, $binding->target_key),
            ])
            ->all());
    }
}
