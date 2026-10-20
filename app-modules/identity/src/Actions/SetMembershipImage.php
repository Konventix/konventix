<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Illuminate\Http\UploadedFile;
use Konventix\Identity\Actions\Concerns\ActsOnOwnAccount;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\MembershipImages;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Media\StoreMediaUpload;

/**
 * Sets a member's avatar or banner from an uploaded file (ADR-0051 §1, step-5
 * R56): stores the upload in the current brand's media library, then points
 * the membership at it. `$kind` is `'avatar'|'banner'`. Only the account
 * holder (or a named system actor) may.
 */
final class SetMembershipImage implements AuthorizesRows, AuthorizingAction
{
    use ActsOnOwnAccount;

    public function __construct(
        private readonly MembershipImages $images,
        private readonly StoreMediaUpload $uploads,
    ) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isOwnAccount($actor, $arguments);
    }

    public function handle(User $user, string $kind, UploadedFile $file): void
    {
        // BrandContext is a scoped binding — resolved here, at call time,
        // never captured on this action (it is not per-request itself).
        $brandId = app(BrandContext::class)->currentOrFail()->getKey();

        $item = $this->uploads->handle(
            brandId: $brandId,
            file: $file,
            altText: null,
            uploadedByUserId: $user->getKey(),
        );

        $this->images->pointAt($user, $kind, $item->getKey());
    }
}
