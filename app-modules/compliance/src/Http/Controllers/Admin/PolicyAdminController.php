<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Admin;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Compliance\Actions\BindPolicy;
use Konventix\Compliance\Actions\CreatePolicy;
use Konventix\Compliance\Actions\UpdatePolicy;
use Konventix\Compliance\Data\CheckoutLegalTextGapData;
use Konventix\Compliance\Data\CheckoutLegalTextRoleData;
use Konventix\Compliance\Data\PolicyData;
use Konventix\Compliance\Data\PolicyVersionData;
use Konventix\Compliance\Enums\PolicyBindingKind;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Queries\PoliciesAdminQuery;
use Konventix\Compliance\Support\CheckoutLegalTexts;
use Konventix\Compliance\Support\PolicyConsoleReader;
use Konventix\Compliance\Support\PolicyMarkdown;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Data\TargetOptionData;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Rules\VisibleBrand;
use Konventix\Platform\Targets\TargetDirectory;

/**
 * Operator console: the policies a brand publishes and their versions
 * (ADR-0029). Until this screen existed, Compliance had no HTTP surface at
 * all — the legal texts every registration depends on were seeder rows.
 *
 * Two capabilities, deliberately separate: `ManagePolicies` writes drafts,
 * `PublishPolicy` makes one binding. Publishing a version that requires
 * consent invalidates everyone's existing agreement and puts the consent
 * gate in front of them on their next visit, which is not the same kind of
 * act as fixing a typo in a draft.
 *
 * Policies are brand-owned (ADR-0010) and the admin host hardens
 * `BrandScope` to zero rows (ADR-0029), so every read here escapes it
 * deliberately — relation reads included (.ai/rules).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class PolicyAdminController
{
    use HasDataTableQuery;

    public function index(Request $request, CheckoutLegalTexts $checkoutLegalTexts, ConsoleScope $scope, ActionDispatcher $dispatcher, PolicyConsoleReader $reader): Response
    {
        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'slug', 'created_at'], default: 'name');

        // D-SEL-01: the brand filter defaults from the console selection. An
        // operator-wide text stays listed under a brand filter, because every
        // brand inherits it until it publishes its own.
        $brandFilter = $this->resolveBrandFilter($request);

        // A brand user reads their brand's texts and the operator-wide ones
        // their brand inherits, never a sibling's (#163): the Query says so.
        $policies = $dispatcher->query(
            PoliciesAdminQuery::class,
            $brandFilter,
            $request->filled('search') ? $request->string('search')->trim()->toString() : null,
        )
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        $ids = array_values($policies->getCollection()->pluck('id')->map(strval(...))->all());

        $versions = $reader->versionsByPolicy($ids);

        $brands = $scope->brands();
        $brandNames = $scope->brandNames();

        $shadows = $reader->shadowCounts($policies->getCollection(), $scope);

        // Which texts on this page are conditional at all (ADR-0066 §9.2).
        // One query for the page, not one per row; the count itself never
        // reaches the list — "bound" or "applies everywhere" is the whole
        // distinction an operator scanning the list needs.
        $boundPolicyIds = $reader->boundPolicyIds($ids);

        return Inertia::render('admin/policies/Index', [
            'policies' => $policies->through(function (Policy $policy) use ($boundPolicyIds, $brandNames, $scope, $shadows, $versions): array {
                /** @var Collection<int, PolicyVersion> $own */
                $own = $versions->get($policy->getKey(), collect());
                $published = $own->firstWhere('state', PolicyVersionState::Published);
                $operatorWide = $policy->isOperatorWide();

                return [
                    'id' => $policy->getKey(),
                    'name' => $policy->name,
                    'slug' => $policy->slug,
                    // Which of the two scopes this row is (GitLab #76). A
                    // list that showed only "Brand: —" for the operator's own
                    // texts would read as broken data rather than as the
                    // fallback every brand inherits.
                    'scope' => $operatorWide ? 'operator' : 'brand',
                    // The operator-wide text a brand user reads but may not
                    // change (#370).
                    'inherited' => $operatorWide && ! $scope->allBrandsAllowed(),
                    'brandName' => $operatorWide
                        ? __('Operator-wide')
                        : ($brandNames[$policy->brand_id] ?? '—'),
                    // How many brands have overridden this operator text —
                    // an operator text binds fewer brands than it looks like
                    // it does once one of them publishes its own.
                    'shadowedByBrands' => $operatorWide ? ($shadows['brandCounts'][$policy->slug] ?? 0) : 0,
                    // ... and, from the other side, whether this brand row is
                    // the override.
                    'shadowsOperator' => ! $operatorWide && in_array($policy->slug, $shadows['operatorSlugs'], true),
                    // D-CPL-04: no binding means this text applies
                    // everywhere the brand sells, which is the default and
                    // needs no marker. A bound one is the exception, so the
                    // list says so.
                    'bound' => in_array((string) $policy->getKey(), $boundPolicyIds, true),
                    'versions' => $own->count(),
                    'publishedVersion' => $published?->version,
                    'requiresConsent' => (bool) $published?->requires_consent,
                    // ISO-8601 with the offset in it: the console renders
                    // every effective date in the reader's own zone, and a
                    // bare `Y-m-d` cannot say which day it means abroad.
                    'effectiveAt' => $published?->effective_at?->toIso8601String(),
                ];
            }),
            'brands' => $this->brandOptions(),
            'canManageOperatorWide' => $scope->allBrandsAllowed(),
            // The convention `CheckoutLegalTexts::SLUGS` is (#200): which
            // two slugs the purchase path looks for, what each one means,
            // and which brands it currently finds nothing under. Until this
            // was on the page, a brand whose AGB lived under `agb` sold
            // without ever asking for an agreement, silently.
            'checkoutRoles' => array_map(
                fn (CheckoutLegalTextRoleData $role): array => $role->toArray(),
                CheckoutLegalTextRoleData::roles(),
            ),
            'checkoutGaps' => array_map(
                fn (CheckoutLegalTextGapData $gap): array => $gap->toArray(),
                CheckoutLegalTextGapData::gapsFor($checkoutLegalTexts, $brands),
            ),
            // What the #222 warning's own "create this text" link asks for:
            // the slug the checkout wants and the brand that is missing it,
            // so the create dialog opens filled in. A link that only landed
            // on this page would leave the operator to retype the very slug
            // getting it wrong caused the problem (#200).
            'createIntent' => $this->createIntent($request),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brandFilter]),
        ]);
    }

    /**
     * The `?create=<slug>&brand=<ulid>` the #222 warning links with, or null.
     *
     * Validated against the checkout convention rather than trusted: the
     * dialog it opens writes a policy, and an arbitrary slug arriving from a
     * URL is how a fourth, unfindable text gets created.
     *
     * @return array{slug: string, brandId: string|null}|null
     */
    private function createIntent(Request $request): ?array
    {
        $slug = $request->string('create')->toString();

        if (CheckoutLegalTextRoleData::forSlug($slug) === null) {
            return null;
        }

        $brandId = $request->string('brand')->toString();

        return [
            'slug' => $slug,
            'brandId' => $brandId === '' ? null : $brandId,
        ];
    }

    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        // Nullable: no brand means the *operator's* copy of a text, which
        // every brand inherits until it publishes its own (GitLab #76). Only
        // reachable from the operator host in the first place (ADR-0029),
        // which is where writing for the whole operator belongs.
        // A brand user may not write the operator's copy (#163): `CreatePolicy`'s
        // row rule answers 403 (step-5 R60), before anything is validated, as
        // the capability gate did. A non-string input counts as no brand, so
        // the operator-only row rule applies to it.
        $input = $request->input('brand_id');
        $dispatcher->assertAllowed(CreatePolicy::class, is_string($input) && $input !== '' ? $input : null);
        $brandId = $request->validate(['brand_id' => ['nullable', 'ulid', new VisibleBrand]])['brand_id'] ?? null;
        $policy = $dispatcher->dispatch(CreatePolicy::class, $brandId, PolicyData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Policy created.')]);

        return to_route('admin.policies.edit', $policy->getKey());
    }

    public function edit(
        Request $request,
        string $policy,
        PolicyMarkdown $markdown,
        CheckoutLegalTexts $checkoutLegalTexts,
        TargetDirectory $targets,
        ConsoleScope $scope,
        ActionDispatcher $dispatcher,
        PolicyConsoleReader $reader,
    ): Response {
        $model = $dispatcher->query(PoliciesAdminQuery::class)->whereKey($policy)->firstOrFail();
        $inherited = $model->isOperatorWide() && ! $scope->allBrandsAllowed();

        $versions = $reader->versionsOf($model);

        // Per version, the number of people holding a live agreement — the
        // number that makes "this text is frozen" concrete for whoever is
        // looking at the editor. Distinct subjects, not rows: a buyer can
        // hold one row per order (#192).
        $consents = $reader->consentCounts($versions);

        $selected = $this->selectedVersion($versions, $request->string('version')->toString());

        return Inertia::render('admin/policies/Edit', [
            'policy' => [
                'id' => $model->getKey(),
                'scope' => $model->isOperatorWide() ? 'operator' : 'brand',
                'inherited' => $inherited,
                'brandName' => $model->isOperatorWide()
                    ? __('Operator-wide')
                    : ($scope->brandNames()[$model->brand_id] ?? '—'),
                'slugFrozen' => $versions->contains(
                    fn (PolicyVersion $version): bool => $version->state !== PolicyVersionState::Draft,
                ),
                ...PolicyData::fromModel($model)->toArray(),
            ],
            // Which role this policy plays at checkout, and the whole
            // catalogue beside it so the editor can say what the other one
            // is (#200). Null where the slug plays none — a privacy policy
            // is a policy the purchase path never asks for.
            'checkoutRole' => CheckoutLegalTextRoleData::forSlug($model->slug)?->toArray(),
            'checkoutRoles' => array_map(
                fn (CheckoutLegalTextRoleData $role): array => $role->toArray(),
                CheckoutLegalTextRoleData::roles(),
            ),
            // #222: the warning belongs on the page an operator is on while
            // they fix it, not only on the list they arrived from. A brand
            // policy reports its own brand; an operator-wide text reports
            // every brand it fails to cover, because that is what editing it
            // affects.
            'checkoutGaps' => array_map(
                fn (CheckoutLegalTextGapData $gap): array => $gap->toArray(),
                $model->isOperatorWide()
                    ? CheckoutLegalTextGapData::gapsFor($checkoutLegalTexts, $scope->brands())
                    : CheckoutLegalTextGapData::gapsFor(
                        $checkoutLegalTexts,
                        $scope->brands()->filter(fn (Brand $brand): bool => $brand->getKey() === $model->brand_id)->values(),
                    ),
            ),
            // ADR-0066 §9.2, the "Where this applies" card. Every label is
            // resolved through Platform's registry and never by reading
            // Event's or Registration's tables (ADR-0004, D-CPL-11); null
            // means the target is gone, which the card renders as
            // `Unknown (event · 01HX…)` with a *Remove* button rather than
            // hiding it.
            'bindings' => $reader->bindings($model, $targets, $inherited ? $scope : null),
            'bindingOptions' => array_map(
                fn (TargetOptionData $option): array => $option->toArray(),
                // An operator-wide policy carries no brand, and the registry
                // then answers for the whole operator — which is exactly the
                // set an operator-wide text may be bound to.
                // An inherited text is read-only for a brand user, and the
                // registry's answer for "no brand" spans every brand of the
                // operator, siblings included: offer nothing (#370).
                $inherited ? [] : $targets->optionsFor($model->brand_id),
            ),
            'bindingKinds' => array_map(fn (PolicyBindingKind $kind): array => [
                'value' => $kind->value,
                'label' => $kind->label(),
                'plural' => $kind->pluralLabel(),
            ], PolicyBindingKind::cases()),
            // D-CPL-16: binding a text is its own capability, separate from
            // writing one. A reader without it sees the card and no controls.
            'canManageBindings' => ! $inherited && Actor::fromPrincipal($request->user())->can(BindPolicy::capability()),
            'versions' => $versions->map(fn (PolicyVersion $version): array => [
                'id' => $version->getKey(),
                'version' => $version->version,
                'state' => $version->state->value,
                'requiresConsent' => $version->requires_consent,
                'effectiveAt' => $version->effective_at?->toIso8601String(),
                'publishedAt' => $version->published_at?->toIso8601String(),
                'consents' => (int) ($consents[$version->getKey()] ?? 0),
                'editable' => ! $inherited && $version->state === PolicyVersionState::Draft,
            ])->all(),
            'selected' => $selected === null ? null : [
                'id' => $selected->getKey(),
                'state' => $selected->state->value,
                'editable' => ! $inherited && $selected->state === PolicyVersionState::Draft,
                'preview' => $markdown->toHtml($selected->content),
                ...PolicyVersionData::fromModel($selected)->toArray(),
            ],
        ]);
    }

    public function update(Request $request, string $policy, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $dispatcher->query(PoliciesAdminQuery::class)->whereKey($policy)->firstOrFail();

        // The inherited operator-wide text is read-only for a brand user
        // (#370): `UpdatePolicy`'s row rule answers 403 (step-5 R60).
        $dispatcher->assertAllowed(UpdatePolicy::class, $model);
        $dispatcher->dispatch(UpdatePolicy::class, $model, PolicyData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Policy saved.')]);

        return to_route('admin.policies.edit', $model->getKey());
    }

    /**
     * The version the editor opens on: the one asked for, else the draft that
     * is being worked on, else the published text, else nothing at all.
     *
     * @param  EloquentCollection<int, PolicyVersion>  $versions
     */
    private function selectedVersion(EloquentCollection $versions, string $requested): ?PolicyVersion
    {
        if ($requested !== '') {
            $match = $versions->firstWhere('id', $requested);

            if ($match !== null) {
                return $match;
            }
        }

        return $versions->firstWhere('state', PolicyVersionState::Draft)
            ?? $versions->firstWhere('state', PolicyVersionState::Published)
            ?? $versions->first();
    }
}
