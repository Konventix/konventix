<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Models\User;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the account's profile of record says, read-only, on the console's
 * account page (#800; ADR-0051 section 2, ADR-0052, ADR-0064, ADR-0089).
 */
#[TypeScript]
final class UserProfileDetailData extends Data
{
    /**
     * @param  list<UserSocialLinkData>  $socialLinks
     */
    public function __construct(
        public readonly ?string $tagline,
        public readonly ?string $statusEmoji,
        #[DataCollectionOf(UserSocialLinkData::class)]
        public readonly array $socialLinks,
        /** `public`, `internal` or `event` (`ProfileVisibility`). */
        public readonly string $profileVisibility,
        public readonly bool $listedInAttendees,
        public readonly bool $showSeatPublicly,
    ) {}

    public static function ofUser(User $user): self
    {
        $links = [];

        foreach ($user->social_links ?? [] as $network => $url) {
            $links[] = new UserSocialLinkData((string) $network, (string) $url);
        }

        return new self(
            $user->tagline,
            $user->status_emoji,
            $links,
            $user->profile_visibility->value,
            $user->listed_in_attendees,
            $user->show_seat_publicly,
        );
    }
}
