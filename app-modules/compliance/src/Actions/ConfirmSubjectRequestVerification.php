<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Compliance\Gdpr\SubjectResolver;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Compliance\Models\DataSubjectRequestVerification;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * The public data-request link (#532): the verification proves the address,
 * so the request opens — for the account behind the address if there is one
 * (an ordinary ULID-backed request, ADR-0050 §3), else for the address alone
 * — unless one of that type is already open, which answers instead (one open
 * request per type per subject, ADR-0050 §5). The verification is spent
 * either way: spending the token IS the replay guard. Answers null for an
 * unknown or expired token (the controller's 404). Dispatched as
 * `compliance:public-request` (step-5 R53).
 */
final class ConfirmSubjectRequestVerification implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function __construct(
        private readonly OpenSubjectRequest $openSubjectRequest,
        private readonly SubjectResolver $resolver,
    ) {}

    public function handle(#[\SensitiveParameter] string $token): ?DataSubjectRequest
    {
        $verification = DataSubjectRequestVerification::findByToken($token);

        if ($verification === null) {
            return null;
        }

        $userId = $this->resolver->resolveUserIdByEmail($verification->email);

        $subject = $userId !== null
            ? SubjectRef::forUser($userId)
            : SubjectRef::forEmail($verification->email);

        $existing = DataSubjectRequest::query()
            ->where('type', $verification->type)
            ->whereIn('state', [DataSubjectRequestState::Received, DataSubjectRequestState::InProgress])
            ->where(function ($query) use ($subject): void {
                $subject->isAccountBacked()
                    ? $query->where('subject_id', $subject->userId)
                    : $query->where('subject_email', $subject->email);
            })
            ->first();

        $request = $existing ?? ($this->openSubjectRequest)(
            $subject,
            $verification->type,
            $verification->type === DataSubjectRequestType::Deletion ? DeletionMode::Anonymize : null,
            $verification->filed_on_brand_id,
        );

        $verification->delete();

        return $request;
    }
}
