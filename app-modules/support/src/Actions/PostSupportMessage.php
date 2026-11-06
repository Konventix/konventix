<?php

declare(strict_types=1);

namespace Konventix\Support\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Support\Actions\Concerns\ChecksSupportScope;
use Konventix\Support\Actions\Concerns\StopsTheEscalation;
use Konventix\Support\Enums\MessageVisibility;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Events\SupportRequestMessagePosted;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestMessage;

/**
 * One entry added to a report's thread (design §4.2, §9.2).
 *
 * The same Action for both kinds, with `visibility` as an argument rather
 * than two methods: the row is identical and the difference is a single
 * column that every reporter-facing query already filters on
 * (`SupportRequestMessage::scopeVisibleToReporter()`). Two Actions would be
 * two places for that filter to drift.
 *
 * It is also the one write S3 will reuse unchanged — a reporter answering
 * through their signed link posts an `external` message with no author id,
 * which is exactly the call below with `authorUserId: null`.
 *
 * `SupportRequestMessagePosted` carries the visibility and **not the body**
 * (§10.4): an internal note is staff-only forever, and an event carrying it
 * would put it into the audit context and into every future listener's
 * reach. The event is what S3's reply mail will hang off, and it is what
 * records the entry in the audit trail today (`AuditableEvent`, §10.8).
 *
 * Dispatched at the outermost commit (`AfterCommit`), for the same reason
 * `OpenSupportRequest` does it: a listener that mails the reporter must not be
 * able to run for a message that then rolled back, which includes a token
 * API dry run (#683). `authorApiTokenId` is set only by the token API: staff
 * without a user id, since a null author already means the reporter.
 */
final class PostSupportMessage implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksSupportScope, StopsTheEscalation;

    public static function capability(): BackedEnum
    {
        return Permission::TriageRequests;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(
        SupportRequest $request,
        MessageVisibility $visibility,
        string $body,
        ?string $authorUserId,
        ?string $authorApiTokenId = null,
    ): SupportRequestMessage {
        $message = DB::transaction(function () use ($request, $visibility, $body, $authorUserId, $authorApiTokenId): SupportRequestMessage {
            $message = SupportRequestMessage::query()->create([
                'support_request_id' => $request->getKey(),
                'author_user_id' => $authorUserId,
                'author_api_token_id' => $authorApiTokenId,
                'visibility' => $visibility,
                'body' => $body,
            ]);

            // An orga message - any author who is not the reporter - is a
            // reaction (D-ESC-05); the reporter's own entry is not.
            if ($authorApiTokenId !== null || ($authorUserId !== null && $authorUserId !== $request->user_id)) {
                $this->stopEscalation($request);
            }

            return $message;
        });

        AfterCommit::dispatch(new SupportRequestMessagePosted(
            requestId: (string) $request->getKey(),
            brandId: $request->filed_on_brand_id,
            messageId: (string) $message->getKey(),
            visibility: $visibility->value,
            authorUserId: $authorUserId,
            authorApiTokenId: $authorApiTokenId,
        ));

        return $message;
    }
}
