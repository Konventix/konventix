<?php

declare(strict_types=1);

namespace Konventix\Community\Connections;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Konventix\Community\Enums\ConnectStatus;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Models\EventSummary;
use Konventix\Community\Models\ProfileConnection;
use Konventix\Community\Profiles\ProfileAccess;
use Konventix\Community\Queries\ConnectionsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The props of "My contacts" (#655, D-BDG-05): requests waiting for an answer
 * (incoming and outgoing) and the accepted contacts grouped by the event they
 * were made at ("met at SX31"), newest event first, the group without an
 * event last.
 *
 * The contact's social handles come straight from their profile, whatever its
 * visibility: that is what an accepted connection unlocks, and it is only the
 * handles, not the rest of a profile the person keeps hidden. The username
 * (and, for an accepted contact, name and avatar) always shows; the tagline of
 * an accepted contact, and name and avatar of a pending request, only where
 * `ProfileAccess` lets this viewer open the profile (0.38.1 review). A contact whose
 * profile a moderator blocked on this brand is left out entirely.
 */
final class ContactsPage
{
    /**
     * @return array<string, mixed>
     */
    public function props(ActionDispatcher $dispatcher, string $userId, ?Authenticatable $viewer = null): array
    {
        /** @var Collection<int, ProfileConnection> $rows */
        $rows = $dispatcher->query(ConnectionsQuery::class)
            ->whereIn('status', [ConnectStatus::Pending->value, ConnectStatus::Accepted->value])
            ->orderByDesc('responded_at')
            ->orderByDesc('requested_at')
            ->get();

        $access = app(ProfileAccess::class);
        $incoming = [];
        $outgoing = [];
        $accepted = [];

        foreach ($rows as $row) {
            $other = $row->requester_id === $userId ? $row->addressee : $row->requester;

            if (! $other instanceof CommunityProfile || $other->member === null || $other->member->isHidden()) {
                continue;
            }

            // What the viewer may open of this person's page (ADR-0052). A contact
            // list has to show who a row is, so the username always stays; the
            // rest of a profile the person has since hidden from this viewer does not.
            $visible = $viewer !== null && $access->resolveById((string) $other->getKey(), $viewer) !== null;

            if ($row->status === ConnectStatus::Accepted) {
                $accepted[] = [$row, $other, $visible];
            } elseif ($row->addressee_id === $userId) {
                $incoming[] = $this->person($row, $other, $visible) + ['requestedAt' => $row->requested_at->toIso8601String()];
            } else {
                $outgoing[] = $this->person($row, $other, $visible) + ['requestedAt' => $row->requested_at->toIso8601String()];
            }
        }

        return [
            'incoming' => $incoming,
            'outgoing' => $outgoing,
            'groups' => $this->groups($accepted),
        ];
    }

    /**
     * @param  list<array{0: ProfileConnection, 1: CommunityProfile, 2: bool}>  $accepted
     * @return list<array<string, mixed>>
     */
    private function groups(array $accepted): array
    {
        $eventIds = array_values(array_unique(array_filter(array_map(fn (array $pair): ?string => $pair[0]->event_id, $accepted))));
        $events = $eventIds === [] ? collect() : EventSummary::query()->whereIn('event_id', $eventIds)->get()->keyBy('event_id');

        $groups = [];

        foreach ($accepted as [$row, $other, $visible]) {
            $key = $row->event_id ?? '';
            $groups[$key] ??= ['eventId' => $row->event_id, 'eventName' => $events->get($key)?->name, 'contacts' => []];
            $groups[$key]['contacts'][] = $this->person($row, $other, true) + [
                'tagline' => $visible ? $other->tagline : null,
                'socialLinks' => $other->social_links ?? (object) [],
                'since' => $row->responded_at?->toIso8601String(),
            ];
        }

        $startsAt = fn (array $group): int => $events->get((string) $group['eventId'])?->starts_at?->getTimestamp() ?? 0;

        return array_values(collect($groups)
            ->sortByDesc(fn (array $group): int => $group['eventId'] === null ? PHP_INT_MIN : $startsAt($group))
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function person(ProfileConnection $row, CommunityProfile $other, bool $showName): array
    {
        return [
            'id' => $row->getKey(),
            'username' => $other->username,
            'displayName' => $showName ? $other->display_name : $other->username,
            'avatarUrl' => $showName ? $other->member?->avatar_url : null,
            'profileUrl' => route('community.profile.show', ['username' => $other->username], absolute: false),
        ];
    }
}
