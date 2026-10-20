<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use Illuminate\Support\Facades\Log;
use Konventix\Compliance\Data\RequestVerificationMailData;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Listeners\NotifySubjectOfRequestOutcome;
use Konventix\Compliance\Models\DataSubjectRequestVerification;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Throwable;

/**
 * The public data-request form (#532): issue a verification for the address
 * and mail its link. Dispatched as `compliance:public-request` (step-5 R53)
 * after the controller's per-address throttle. A mail that cannot be sent is
 * logged and swallowed: the answer to the form is the same either way, so it
 * tells nobody whether an address exists (ADR-0050 §5).
 */
final class RequestSubjectRequestVerification implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public function __construct(private readonly SendMessage $sendMessage) {}

    public function handle(string $email, DataSubjectRequestType $type, ?string $filedOnBrandId): void
    {
        [, $plain] = DataSubjectRequestVerification::issue($email, $type, $filedOnBrandId);

        try {
            $this->sendMessage->handle(new SendMessageRequest(
                recipientId: null,
                templateKey: NotifySubjectOfRequestOutcome::REQUEST_VERIFICATION,
                payload: new RequestVerificationMailData(
                    requestType: $type->value,
                    verifyUrl: route('data-requests.public.verify', ['token' => $plain]),
                    expiresInHours: DataSubjectRequestVerification::TTL_HOURS,
                ),
                recipientEmail: $email,
            ));
        } catch (Throwable $exception) {
            Log::warning('Could not send a data-request verification mail.', ['reason' => $exception->getMessage()]);
        }
    }
}
