<?php

declare(strict_types=1);

namespace Konventix\Competition\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Competition\Data\RosterMemberData;
use Konventix\Competition\Models\ParticipantProfile;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Users\OpenableProfiles;

/**
 * How a person is named on a page a participant or a visitor reads
 * (ADR-0065): the handle, never the display name. The console and the
 * documents keep `ParticipantProfile::displayNamesFor()`.
 *
 * The handle comes from this module's own `ParticipantProfile` (ADR-0004,
 * never from Identity). A profile link is `/u/{username}`, brand-relative,
 * and exists only while Community is active for the brand and only for a
 * profile the viewer may open (`OpenableProfiles`: `/u/…` answers 404 for
 * every denial, so a link the viewer cannot follow is not printed). A person
 * with no handle — never projected, or erased (#336) — is a
 * `RosterMemberData` with a null `username`, and the page prints a neutral
 * placeholder.
 *
 * Not an Action and not a Query: it reads this module's read model for the
 * page assemblers (`Pages\TournamentPages`, `Pages\MyTournamentsPage`) and
 * for the controllers' refusal sentences, which may not call a model.
 */
final class ParticipantHandles
{
    /**
     * @param  list<string>  $userIds
     * @return array<string, RosterMemberData> keyed by user id
     */
    public function for(array $userIds, ?Authenticatable $viewer): array
    {
        $usernames = ParticipantProfile::usernamesFor($userIds);

        $openable = OpenableProfiles::among(
            array_keys(array_filter($usernames, static fn (?string $username): bool => $username !== null)),
            $viewer,
            $this->communityIsActive(),
        );

        $people = [];

        foreach ($usernames as $userId => $username) {
            $people[$userId] = new RosterMemberData(
                username: $username,
                profileUrl: $username !== null && isset($openable[$userId]) ? self::profilePath($username) : null,
            );
        }

        return $people;
    }

    /**
     * The profile link each handle gets for this viewer, or null: the same
     * rule as `for()`, asked by handle. The competition page's public part is
     * built once for a guest and shared, so a signed-in viewer's links are
     * worked out again from the handles that part already carries.
     *
     * @param  list<string>  $usernames
     * @return array<string, string|null> keyed by username
     */
    public function profileUrlsFor(array $usernames, ?Authenticatable $viewer): array
    {
        if ($usernames === []) {
            return [];
        }

        /** @var array<string, string> $ids */
        $ids = ParticipantProfile::query()
            ->whereNull('anonymized_at')
            ->whereIn('username', array_values(array_unique($usernames)))
            ->pluck('user_id', 'username')
            ->all();

        $openable = OpenableProfiles::among(array_values($ids), $viewer, $this->communityIsActive());

        $urls = [];

        foreach ($usernames as $username) {
            $urls[$username] = isset($ids[$username], $openable[$ids[$username]]) ? self::profilePath($username) : null;
        }

        return $urls;
    }

    /**
     * Each person as one printable word for a sentence a participant reads,
     * `@mia` or the neutral "Player". Plain text: no link, no name.
     *
     * @param  list<string>  $userIds
     * @return array<string, string> keyed by user id
     */
    public function labelsFor(array $userIds): array
    {
        return ParticipantProfile::handleLabelsFor($userIds);
    }

    /**
     * ADR-0051 §7's literal path, not a route helper: the page stays on the
     * brand's own host, and Wayfinder knows no Community route from here.
     */
    private static function profilePath(string $username): string
    {
        return '/u/'.$username;
    }

    private function communityIsActive(): bool
    {
        return app(ModuleGate::class)->isActive('community');
    }
}
