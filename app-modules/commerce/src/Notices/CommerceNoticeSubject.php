<?php

declare(strict_types=1);

namespace Konventix\Commerce\Notices;

use Konventix\Commerce\Enums\Permission;
use Konventix\Messaging\Contracts\NoticeSubject;
use Konventix\Messaging\Notices\NoticeSubjectRef;
use Konventix\Platform\Enums\Permission as PlatformPermission;
use Konventix\Platform\Permissions\PermissionHolders;
use Spatie\LaravelData\Data;

/**
 * What a Commerce notice is about — an order, a payment or a product variant
 * (`OperationsNotices::SUBJECT_*`) — as Messaging asks about it (D-NTF-02,
 * #649 AP5). One answer for all three: who may see Commerce's operations on a
 * brand is the same question whichever row the notice names.
 *
 * - **Viewers** are the brand's holders of `commerce.manage-products` (the
 *   people every Commerce notice reached before 0.37.0, through Platform's
 *   `PermissionHolders` as then) plus the operator's admins
 *   (`platform.access-admin`, D-NTF-06 stage 1). They are the recipient guard
 *   of every stage (D-ESC-09) and the people who may acknowledge (D-NTF-04).
 *   A notice without a brand — Commerce raises none — would be the admins'.
 * - **No reaction of its own**: nothing an operator does to an order or a
 *   payment says "I have seen the notice", so acknowledging is the reaction
 *   (D-NTF-04) and Messaging counts it without asking here.
 * - **The payload** is the one it was raised with: the title, detail and link
 *   were composed when it happened, which is what the old fan-out sent too.
 */
final class CommerceNoticeSubject implements NoticeSubject
{
    public function __construct(private readonly PermissionHolders $holders) {}

    public function viewers(string $operatorId, ?string $brandId): array
    {
        $ids = $this->holders->userIdsWithPermission($operatorId, PlatformPermission::AccessAdmin->value);

        if ($brandId !== null) {
            $ids = [...$this->holders->userIdsWithPermission($brandId, Permission::ManageProducts->value), ...$ids];
        }

        return array_values(array_unique($ids));
    }

    public function hasReaction(NoticeSubjectRef $subject): bool
    {
        return false;
    }

    public function payload(NoticeSubjectRef $subject): ?Data
    {
        return null;
    }
}
