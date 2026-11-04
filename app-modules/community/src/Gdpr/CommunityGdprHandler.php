<?php

declare(strict_types=1);

namespace Konventix\Community\Gdpr;

use Illuminate\Support\Facades\Log;
use Konventix\Community\Models\CommunityEventParticipation;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Community\Models\EventPresence;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\ProfileConnection;
use Konventix\Community\Models\Room;
use Konventix\Community\Models\RoomMute;
use Konventix\Community\Models\RoomRead;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Platform\Interactions\SubjectPurger;
use Konventix\Platform\Rooms\RoomSubjectRegistry;
use Throwable;

/**
 * Community's contribution to GDPR export and deletion: the profile-wall
 * shapes Task 9 built and ADR-0052's visibility/event-participation
 * additions (ADR-0003 — every module implements this from its own
 * ServiceProvider, never wired centrally).
 *
 * Community holds nothing keyed by a bare email address (accounts are
 * Identity's), so both methods return early for an email-only subject —
 * that is the honest no-op the contract calls for, not an error.
 *
 * Every model here is either operator-wide (`CommunityProfile`, no brand
 * scope to escape) or brand-owned (`BelongsToBrand`); the brand-owned ones
 * are queried with `withoutBrandScope()` because this runs off any host,
 * with no ambient brand in context (.ai/rules/app-modules-src.md).
 *
 * **Comments, likes and reports are Platform's** (ADR-0076): its handler
 * exports them and anonymises the person's own contributions elsewhere.
 * What stays here is what this module owns: the person's wall goes with
 * their profile (`SubjectPurger`), then event participation, brand
 * membership, and finally the profile row itself — the read model with
 * nothing left pointing at it.
 *
 * **The event shoutbox** (design §7) follows the same line, in four
 * moves the spec names and one it implies:
 *
 * - **Messages the subject authored are deleted outright** — a shoutbox
 *   line is not a business record — and the interactions anybody filed on
 *   them go first (`SubjectPurger`), because a report about a line that no
 *   longer exists has nothing left to be a fact about. Reports the subject
 *   filed themselves are Platform's to anonymise.
 * - **`community_event_presence`**, the admission badge, is exported and
 *   deleted with the subject.
 * - **Their ULID in a moderator column on somebody else's row is nulled,
 *   and the row stays**: who removed a line (`deleted_by_user_id`), who
 *   locked a room (`locked_by_user_id`), who muted somebody
 *   (`muted_by_user_id`), who blocked a profile (`hidden_by_user_id` on the
 *   brand membership, #110).
 *   The act is a fact about the other person's line or room; who did it is
 *   the subject's.
 * - **Read markers** (0.21.0) are the person's own and go with them.
 * - **Mutes held against the subject are exported and deleted.** The row
 *   is about nobody else, and the account it silences is being erased.
 *
 * **Lines from every room kind are covered** (0.21.0, spec A7.4): the
 * export keeps the key `shoutbox_messages` so earlier exports and tests stay
 * stable, and each line now carries its `source` and the `room_title` its
 * subject module gives it. Export and erasure are keyed on
 * `author_user_id` only. `author_label` — the in-game name on a line the
 * game relayed — is deliberately not a key: it holds the in-game names of
 * players with no linked account (no user id on the line), so it cannot be
 * tied to a person here, and a line that does carry an `author_user_id` is
 * covered by that key already.
 *
 * **Connections** (0.38.0, #655) are exported by role, state and the other
 * person's handle, and erased outright, on both sides of the pair.
 *
 * The connection state — online, away, active in a room — is never on
 * disk (ADR-0067 decision 3), so there is nothing here for it: it is a
 * Redis key with a TTL and lapses on its own.
 *
 * Both methods are idempotent: a second call finds nothing left to touch.
 */
final class CommunityGdprHandler implements GdprHandler
{
    public function module(): string
    {
        return 'community';
    }

    public function exportFor(SubjectRef $subject): array
    {
        if (! $subject->isAccountBacked()) {
            return [];
        }

        $subjectId = $subject->userId;

        /** @var CommunityProfile|null $profile */
        $profile = CommunityProfile::query()->find($subjectId);

        return [
            'profile' => $profile === null ? null : [
                'username' => $profile->username,
                'display_name' => $profile->display_name,
                'tagline' => $profile->tagline,
                'status_emoji' => $profile->status_emoji,
                'social_links' => $profile->social_links,
                'visibility' => $profile->visibility,
            ],
            'memberships' => CommunityMember::withoutBrandScope()
                ->where('user_id', $subjectId)
                ->orderBy('member_since')
                ->get()
                ->map(fn (CommunityMember $member): array => [
                    'brand_id' => $member->brand_id,
                    'member_since' => $member->member_since->toIso8601String(),
                    'avatar_url' => $member->avatar_url,
                    'banner_url' => $member->banner_url,
                    'hidden_at' => $member->hidden_at?->toIso8601String(),
                    'hidden_reason' => $member->hidden_reason,
                ])
                ->all(),
            'event_participations' => CommunityEventParticipation::withoutBrandScope()
                ->where('user_id', $subjectId)
                ->orderBy('created_at')
                ->get()
                ->map(fn (CommunityEventParticipation $participation): array => [
                    'brand_id' => $participation->brand_id,
                    'event_id' => $participation->event_id,
                    'confirmed' => $participation->confirmed,
                ])
                ->all(),
            'connections' => $this->exportConnections($subjectId),
            ...$this->exportShoutbox($subjectId),
        ];
    }

    /**
     * The subject's Connect rows (#655): who asked whom, the state and when.
     * The other person appears by their public handle (`username`) only; their
     * social handles, which an accepted connection shows, are theirs and are
     * not part of this export.
     *
     * @return array<int, array<string, mixed>>
     */
    private function exportConnections(string $subjectId): array
    {
        $rows = ProfileConnection::withoutBrandScope()->involving($subjectId)->orderBy('id')->get();
        $handles = CommunityProfile::usernamesFor($rows->map(fn (ProfileConnection $row): string => $row->otherUserId($subjectId))->all());

        return $rows
            ->map(fn (ProfileConnection $row): array => [
                'brand_id' => $row->brand_id,
                'role' => $row->requester_id === $subjectId ? 'requester' : 'addressee',
                'other_username' => $handles[$row->otherUserId($subjectId)] ?? null,
                'event_id' => $row->event_id,
                'status' => $row->status->value,
                'blocked_by_me' => $row->blocked_by_user_id === $subjectId,
                'requested_at' => $row->requested_at->toIso8601String(),
                'responded_at' => $row->responded_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * The event shoutbox's share of the export (design §7): the subject's
     * own lines — a removed one too, with when it was removed but not by
     * whom — the mutes held against them, and their
     * admission badges. Somebody else's ULID never appears here.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function exportShoutbox(string $subjectId): array
    {
        $messages = Message::withoutBrandScope()->where('author_user_id', $subjectId)->orderBy('id')->get();
        $reads = RoomRead::withoutBrandScope()->where('user_id', $subjectId)->orderBy('id')->get();

        // One read of the rooms for every line and marker, not one per marker.
        $titles = $this->roomTitles($messages->pluck('room_id')->merge($reads->pluck('room_id'))->unique()->values()->all());

        return [
            'shoutbox_messages' => $messages
                ->map(fn (Message $message): array => [
                    'id' => $message->id,
                    'brand_id' => $message->brand_id,
                    'room_id' => $message->room_id,
                    'room_title' => $titles[$message->room_id] ?? null,
                    'source' => $message->source->value,
                    'body' => $message->body,
                    'posted_at' => $message->created_at?->toIso8601String(),
                    'removed_at' => $message->deleted_at?->toIso8601String(),
                ])
                ->all(),
            'shoutbox_mutes' => RoomMute::withoutBrandScope()
                ->where('user_id', $subjectId)
                ->orderBy('id')
                ->get()
                ->map(fn (RoomMute $mute): array => [
                    'brand_id' => $mute->brand_id,
                    'room_id' => $mute->room_id,
                    'reason' => $mute->reason,
                    'muted_at' => $mute->created_at?->toIso8601String(),
                    'expires_at' => $mute->expires_at?->toIso8601String(),
                ])
                ->all(),
            'room_reads' => $reads
                ->map(fn (RoomRead $read): array => [
                    'brand_id' => $read->brand_id,
                    'room_id' => $read->room_id,
                    'room_title' => $titles[$read->room_id] ?? null,
                    'last_read_message_id' => $read->last_read_message_id,
                    'updated_at' => $read->updated_at?->toIso8601String(),
                ])
                ->all(),
            'event_presence' => EventPresence::withoutBrandScope()
                ->where('user_id', $subjectId)
                ->orderBy('id')
                ->get()
                ->map(fn (EventPresence $presence): array => [
                    'brand_id' => $presence->brand_id,
                    'event_id' => $presence->event_id,
                    'checked_in' => $presence->checked_in,
                    'last_direction' => $presence->last_direction,
                    'updated_at' => $presence->updated_at?->toIso8601String(),
                ])
                ->all(),
        ];
    }

    /**
     * Spec A7.4: "GDPR export includes lines from all rooms with the room's
     * title" — the subject module's own words for it, `null` when nobody
     * answers for the kind any more or the subject cannot be described.
     *
     * @param  array<int, mixed>  $roomIds
     * @return array<string, string>
     */
    private function roomTitles(array $roomIds): array
    {
        $titles = [];

        foreach (Room::withoutBrandScope()->whereIn('id', $roomIds)->get() as $room) {
            $type = app(RoomSubjectRegistry::class)->find($room->subject_type);
            $title = null;

            if ($type !== null) {
                try {
                    $title = $type->describe($room->subject_id)->title;
                } catch (Throwable) {
                    // The id only, never text: the room's lines are personal data.
                    Log::warning('community.room.describe_failed', ['room_id' => $room->id]);
                }
            }

            if (is_string($title)) {
                $titles[$room->id] = $title;
            }
        }

        return $titles;
    }

    public function delete(SubjectRef $subject, DeletionMode $mode): void
    {
        if (! $subject->isAccountBacked()) {
            return;
        }

        $subjectId = $subject->userId;

        // The wall goes with the profile; the person's comments elsewhere are
        // anonymised by Platform's handler.
        app(SubjectPurger::class)->purge('community', 'profile', [$subjectId]);

        $this->eraseShoutbox($subjectId);

        // Connect (#655): every row the person is part of goes, a request they
        // sent or got, a contact, a block either way. The other side's contact
        // list simply loses them.
        ProfileConnection::withoutBrandScope()->involving($subjectId)->delete();

        CommunityEventParticipation::withoutBrandScope()->where('user_id', $subjectId)->delete();
        // A moderator's own ULID on somebody else's blocked membership is nulled, the
        // block stays (the act is a fact about that profile; who did it is the subject's).
        CommunityMember::withoutBrandScope()->where('hidden_by_user_id', $subjectId)->update(['hidden_by_user_id' => null]);
        CommunityMember::withoutBrandScope()->where('user_id', $subjectId)->delete();
        CommunityProfile::query()->whereKey($subjectId)->delete();
    }

    /**
     * See the class docblock. Query-level `update()`s, not `fill()`: the
     * actor columns of the tombstone and lock pairs are off
     * `$fillable` precisely so that nothing sets them in passing, and
     * nulling one here is the deliberate act that rule exists to force.
     */
    private function eraseShoutbox(string $subjectId): void
    {
        $authored = array_values(array_map(strval(...), Message::withoutBrandScope()->where('author_user_id', $subjectId)->pluck('id')->all()));

        app(SubjectPurger::class)->purge('community', 'message', $authored);
        Message::withoutBrandScope()->where('author_user_id', $subjectId)->delete();

        Message::withoutBrandScope()
            ->where('deleted_by_user_id', $subjectId)
            ->update(['deleted_by_user_id' => null]);
        Room::withoutBrandScope()
            ->where('locked_by_user_id', $subjectId)
            ->update(['locked_by_user_id' => null]);
        RoomMute::withoutBrandScope()
            ->where('muted_by_user_id', $subjectId)
            ->update(['muted_by_user_id' => null]);

        RoomMute::withoutBrandScope()->where('user_id', $subjectId)->delete();
        RoomRead::withoutBrandScope()->where('user_id', $subjectId)->delete();
        EventPresence::withoutBrandScope()->where('user_id', $subjectId)->delete();
    }
}
