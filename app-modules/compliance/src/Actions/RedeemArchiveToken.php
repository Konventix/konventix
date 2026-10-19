<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * An account-less subject's one-time archive link (#532): the token is spent
 * on the first download. Answers the request whose archive the caller may
 * stream, or null (unknown, spent or expired — the controller's 404).
 * Dispatched as `compliance:archive-token` (step-5 R53).
 */
final class RedeemArchiveToken implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function handle(#[\SensitiveParameter] string $token): ?DataSubjectRequest
    {
        $model = DataSubjectRequest::query()
            ->where('archive_token_hash', hash('sha256', $token))
            ->first();

        if ($model === null || ! $model->hasDownloadableArchive()) {
            return null;
        }

        $model->forceFill(['archive_token_hash' => null])->save();

        return $model;
    }
}
