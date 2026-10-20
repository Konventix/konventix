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
use Konventix\Compliance\Data\PolicyVersionData;
use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Exceptions\PolicyVersionNeedsEffectiveDateException;
use Konventix\Compliance\Exceptions\PolicyVersionSupersededException;
use Konventix\Compliance\Http\Controllers\Api\Concerns\LocatesPolicies;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Compliance\Queries\ManagedPoliciesQuery;
use Konventix\Compliance\Queries\PublishablePoliciesQuery;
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
    #[Returns(shape: ['id' => 'string', 'policyId' => 'string', 'version' => 'string', 'state' => 'string', 'requiresConsent' => 'bool', 'lawfulBasis' => 'string', 'effectiveAt' => '?datetime', 'publishedAt' => '?datetime'], status: 201)]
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

        return response()->json(['data' => self::map($version)], $created ? 201 : 200);
    }

    /**
     * Publishes a draft: supersedes the policy's previous published version.
     * Repeating it on an already published version answers 200 untouched;
     * a superseded one cannot come back this way (409).
     */
    #[Endpoint(summary: 'Publish a draft policy version', errors: ['validation_failed', 'http_409'], requestShape: ['effectiveAt' => '?datetime'], query: ['brand' => 'string'])]
    #[Returns(shape: ['id' => 'string', 'policyId' => 'string', 'version' => 'string', 'state' => 'string', 'requiresConsent' => 'bool', 'lawfulBasis' => 'string', 'effectiveAt' => '?datetime', 'publishedAt' => '?datetime'])]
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

        return response()->json(['data' => self::map($published)]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(PolicyVersion $version): array
    {
        return [
            'id' => (string) $version->getKey(),
            'policyId' => (string) $version->policy_id,
            'version' => $version->version,
            'state' => $version->state->value,
            'requiresConsent' => $version->requires_consent,
            'lawfulBasis' => $version->lawful_basis->value,
            'effectiveAt' => $version->effective_at?->toIso8601String(),
            'publishedAt' => $version->published_at?->toIso8601String(),
        ];
    }
}
