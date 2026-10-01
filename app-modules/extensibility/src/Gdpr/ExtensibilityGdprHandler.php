<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Gdpr;

use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Extensibility\Models\ApiToken;

/**
 * An API token outlives the person who issued it (ADR-0073): erasure keeps the
 * token and forgets who issued or revoked it. The export lists what the user
 * issued — never a secret or a hash. Both methods are idempotent.
 */
final class ExtensibilityGdprHandler implements GdprHandler
{
    public function module(): string
    {
        return 'extensibility';
    }

    public function exportFor(SubjectRef $subject): array
    {
        if (! $subject->isAccountBacked()) {
            return [];
        }

        return [
            'api_tokens' => ApiToken::query()
                ->where('issued_by_user_id', $subject->userId)
                ->orderBy('id')
                ->get()
                ->map(fn (ApiToken $token): array => [
                    'name' => $token->name,
                    'created_at' => $token->created_at?->toIso8601String(),
                    'expires_at' => $token->expires_at?->toIso8601String(),
                    'revoked_at' => $token->revoked_at?->toIso8601String(),
                ])
                ->all(),
        ];
    }

    public function delete(SubjectRef $subject, DeletionMode $mode): void
    {
        if (! $subject->isAccountBacked()) {
            return;
        }

        ApiToken::query()->where('issued_by_user_id', $subject->userId)->update(['issued_by_user_id' => null]);
        ApiToken::query()->where('revoked_by_user_id', $subject->userId)->update(['revoked_by_user_id' => null]);
    }
}
