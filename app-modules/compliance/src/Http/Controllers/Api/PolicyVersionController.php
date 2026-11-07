<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Konventix\Compliance\Actions\DraftPolicyVersion;
use Konventix\Compliance\Actions\DraftReferencedPolicyVersion;
use Konventix\Compliance\Actions\PublishPolicyVersion;
use Konventix\Compliance\Actions\UpdatePolicyVersion;
use Konventix\Compliance\Data\CompliancePolicyVersionData;
use Konventix\Compliance\Data\PolicyVersionData;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Exceptions\PolicyVersionNeedsEffectiveDateException;
use Konventix\Compliance\Exceptions\PolicyVersionSupersededException;
use Konventix\Compliance\Exceptions\PublishedPolicyVersionIsImmutableException;
use Konventix\Compliance\Http\Controllers\Api\Concerns\LocatesPolicies;
use Konventix\Compliance\Queries\ManagedPoliciesQuery;
use Konventix\Compliance\Queries\PublishablePoliciesQuery;
use Konventix\Compliance\Queries\ViewablePoliciesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Models\Scopes\BrandScope;

final class PolicyVersionController
{
    use LocatesPolicies;

    /**
     * Drafts a Markdown version (never published here). With a `reference` a
     * repeat answers the version already registered under it: 201 when new,
     * 200 on a repeat. A label the policy already has is a 422 on `version`.
     */
    #[Endpoint(summary: 'Draft a policy version from Markdown', errors: ['validation_failed', 'http_409'], requestShape: ['contentMarkdown' => 'string', 'reference' => '?string', 'source' => '?string', 'version' => 'string'], query: ['brand' => 'string'])]
    #[Returns(data: CompliancePolicyVersionData::class, status: 201)]
    public function store(Request $request, string $policy, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->policy($request, $policy, $dispatcher->query(ManagedPoliciesQuery::class));

        $request->validate([
            'contentMarkdown' => ['required', 'string', 'max:100000'],
            'reference' => ['nullable', 'string', 'max:255'],
            'source' => ['nullable', 'string', 'max:64'],
        ]);
        $data = PolicyVersionData::validateAndCreate([...$request->all(), 'content' => $request->input('contentMarkdown')]);
        $reference = $request->input('reference');

        try {
            [$version, $created] = $reference === null || $reference === ''
                ? [$dispatcher->dispatch(DraftPolicyVersion::class, $model, $data), true]
                : $dispatcher->dispatch(DraftReferencedPolicyVersion::class, $model, $data, (string) ($request->input('source') ?: 'api'), (string) $reference);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['version' => $e->getMessage()]);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'A version with this label was created concurrently; retry.');
        }

        return response()->json(['data' => CompliancePolicyVersionData::ofModel($version)->toArray()], $created ? 201 : 200);
    }

    /** One version with its Markdown text, from the policy the token may read. */
    #[Endpoint(summary: 'Show a policy version with its text', query: ['brand' => 'string'])]
    #[Returns(data: CompliancePolicyVersionData::class)]
    public function show(Request $request, string $policy, string $version, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->policy($request, $policy, $dispatcher->query(ViewablePoliciesQuery::class));
        $row = $model->versions()->withoutGlobalScope(BrandScope::class)->whereKey($version)->firstOrFail();

        return response()->json(['data' => CompliancePolicyVersionData::ofModel($row, true)->toArray()]);
    }

    /**
     * Replaces a **draft** version's label, text and terms (the console's
     * draft editor, `UpdatePolicyVersion`). A published or superseded version
     * is what people agreed to and stays as it is: 409, draft a new one.
     */
    #[Endpoint(summary: 'Replace a draft policy version\'s text and terms', errors: ['validation_failed', 'http_409'], requestShape: ['contentMarkdown' => 'string', 'version' => 'string', 'requiresConsent' => 'bool', 'lawfulBasis' => 'string', 'effectiveAt' => '?datetime'], query: ['brand' => 'string'])]
    #[Returns(data: CompliancePolicyVersionData::class)]
    public function update(Request $request, string $policy, string $version, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->policy($request, $policy, $dispatcher->query(ManagedPoliciesQuery::class));
        $row = $model->versions()->withoutGlobalScope(BrandScope::class)->whereKey($version)->firstOrFail();

        $request->validate(['contentMarkdown' => ['required', 'string', 'max:100000']]);
        $data = PolicyVersionData::validateAndCreate([...$request->all(), 'content' => $request->input('contentMarkdown')]);

        try {
            $updated = $dispatcher->dispatch(UpdatePolicyVersion::class, $row, $data);
        } catch (PublishedPolicyVersionIsImmutableException $e) {
            abort(409, $e->getMessage());
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['version' => 'The policy already has a version with this label.']);
        }

        return response()->json(['data' => CompliancePolicyVersionData::ofModel($updated, true)->toArray()]);
    }

    /**
     * Publishes a draft: supersedes the policy's previous published version.
     * Repeating it on an already published version answers 200 untouched;
     * a superseded one cannot come back this way (409).
     */
    #[Endpoint(summary: 'Publish a draft policy version', errors: ['validation_failed', 'http_409'], requestShape: ['effectiveAt' => '?datetime'], query: ['brand' => 'string'])]
    #[Returns(data: CompliancePolicyVersionData::class)]
    public function publish(Request $request, string $policy, string $version, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->policy($request, $policy, $dispatcher->query(PublishablePoliciesQuery::class));
        $row = $model->versions()->withoutGlobalScope(BrandScope::class)->whereKey($version)->firstOrFail();

        if (! $dispatcher->can(PublishPolicyVersion::class, $row)) {
            throw new AuthorizationException;
        }

        $validated = $row->state === PolicyVersionState::Draft
            ? $request->validate(['effectiveAt' => [$row->effective_at === null ? 'required' : 'nullable', 'date']])
            : [];
        $effectiveAt = $validated['effectiveAt'] ?? null;

        try {
            $published = $dispatcher->dispatch(PublishPolicyVersion::class, $row, $effectiveAt === null ? null : CarbonImmutable::parse($effectiveAt)->utc());
        } catch (PolicyVersionNeedsEffectiveDateException $e) {
            throw ValidationException::withMessages(['effectiveAt' => $e->getMessage()]);
        } catch (PolicyVersionSupersededException $e) {
            abort(409, $e->getMessage());
        }

        return response()->json(['data' => CompliancePolicyVersionData::ofModel($published)->toArray()]);
    }
}
