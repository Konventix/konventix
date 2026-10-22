<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\MembershipImages;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Brands\BrandMemberLookup;
use Konventix\Platform\Models\Brand;

/**
 * Resets parts of an account's public profile on a moderator's request (#110).
 * `tagline`, `status_emoji` and `social_links` are operator-wide columns on
 * `users`; `avatar` and `banner` belong to the membership on `$brandId` and
 * go through {@see MembershipImages::clear()}, which releases the media
 * usage and announces `BrandMembershipProfileUpdated`. A changed column is
 * announced with `UserProfileUpdated` so every projection converges — the
 * same event a self-service save emits. Username and display name are never
 * reset here (unique, NOT NULL; renaming someone is a support case).
 *
 * Step 5 (R7/R53): system-only, dispatched as `identity:profile-fields-reset` by `ApplyProfileFieldsReset`.
 */
final class ResetProfileFields implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    /** @var list<string> */
    private const array COLUMNS = ['tagline', 'status_emoji', 'social_links'];

    /**
     * @param  list<string>  $fields
     */
    public function handle(User $user, array $fields, string $brandId): void
    {
        $columns = [];
        $brand = Brand::query()->find($brandId);

        // The columns are the account's, but a moderator only reaches the people of their
        // own operator: with no membership on any of its brands the account columns stay (#431).
        if (! $this->isKnownToOperatorOf($brand, $user)) {
            $fields = array_values(array_diff($fields, self::COLUMNS));
        }

        foreach (self::COLUMNS as $column) {
            if (in_array($column, $fields, true)) {
                $columns[$column] = null;
            }
        }

        if ($columns !== []) {
            DB::transaction(fn () => $user->forceFill($columns)->save());

            $updated = new UserProfileUpdated(
                userId: (string) $user->getKey(),
                email: $user->email,
                displayName: $user->name,
                username: $user->username,
                tagline: $user->tagline,
                statusEmoji: $user->status_emoji,
                socialLinks: $user->social_links ?? [],
                visibility: $user->profile_visibility->value,
                listedInAttendees: $user->listed_in_attendees,
                locale: $user->locale,
                updatedAt: now()->toIso8601String(),
                showSeatPublicly: $user->show_seat_publicly,
            );
            DB::afterCommit(static fn () => event($updated));
        }

        $kinds = array_values(array_intersect(['avatar', 'banner'], $fields));
        if ($kinds === [] || $brand === null) {
            return;
        }

        app(BrandContext::class)->withBrand($brand, function () use ($user, $kinds): void {
            // No membership on this brand: there is no image of theirs to reset.
            if (! BrandMembership::query()->where('user_id', $user->getKey())->exists()) {
                return;
            }

            foreach ($kinds as $kind) {
                app(MembershipImages::class)->clear($user, $kind);
            }
        });
    }

    /**
     * Whether the person holds a membership on any brand of the operator that
     * owns `$brand`. A brand without an operator only counts its own members.
     */
    private function isKnownToOperatorOf(?Brand $brand, User $user): bool
    {
        if ($brand === null) {
            return false;
        }

        $brandIds = $brand->operator_id === null
            ? [(string) $brand->getKey()]
            : Brand::query()->where('operator_id', $brand->operator_id)->pluck('id')->map(strval(...))->values()->all();

        // Community's told-list asks the same lookup, so told and done agree (#431).
        return app(BrandMemberLookup::class)->memberBrandIds((string) $user->getKey(), $brandIds) !== [];
    }
}
