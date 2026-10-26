<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Programme;

use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcasePhase;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Illuminate\Support\Collection;
use Konventix\Community\Actions\HideProfile;
use Konventix\Community\Actions\MuteParticipant;
use Konventix\Community\Actions\PostMessage;
use Konventix\Community\Actions\RemoveMessage;
use Konventix\Community\Data\PostMessageData;
use Konventix\Community\Models\CommunityMember;
use Konventix\Community\Models\EventPresence;
use Konventix\Community\Models\Message;
use Konventix\Community\Models\Room;
use Konventix\Community\Rooms\RoomResolver;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionMatch;
use Konventix\Competition\Models\CompetitionTeam;
use Konventix\Competition\Models\CompetitionTeamMember;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\MatchSlot;
use Konventix\Identity\Actions\UpdateOwnProfile;
use Konventix\Identity\Data\ProfileUpdateData;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\InteractionComment;
use Konventix\Platform\Rooms\RoomSubjectKind;

/**
 * The brand's community (Community, STORY.md "Community"): profiles that
 * can be looked at, walls with posts and replies, the event shoutbox, the
 * chat of a running match, a muted participant and a blocked profile.
 *
 * Brand-wide, once (`setUp`): the personas and a handful of members get a
 * tagline, a status emoji and a social link (only where they have none
 * yet, so an edit by the person survives), the walls of four personas and
 * three members hold posts and replies, and one member's profile is blocked
 * with a reason.
 *
 * Per event, in `Live`, because a room closes with `EventConcluded` (at
 * `Close`) and a closed room refuses every post:
 *
 * - Live: the shoutbox history of the running edition, one participant
 *   muted for the rest of the event after an advertising line a moderator
 *   removed, and the chat of a match of David's team, when Competition
 *   seeded one.
 * - Rückblick and Archiv: a short shoutbox history, which the retention
 *   clock sweeps 30 days after the event closed (`community:sweep-rooms`):
 *   on a real instance these rooms are tombstones soon after the seed, as
 *   they would be after a real event.
 *
 * Posting goes through `PostMessage` as `community:showcase-seed`; its
 * five-lines-per-ten-seconds budget is kept by never letting one person
 * write more than four lines in one room. Lines are stamped across the
 * event so the wall reads like a day on the floor.
 */
final class ShowcaseCommunity
{
    /**
     * Member number => tagline, status emoji. Public profiles (every third
     * member) and event-visible ones (the member number leaves 2 mod 3).
     *
     * @var array<int, array{0: string, 1: string}>
     */
    private const array MEMBER_PROFILES = [
        2 => ['Fotografiert gern die Hallenstimmung', '📷'],
        3 => ['Rocket League seit Tag eins', '🚀'],
        5 => ['Quizmaster in Ausbildung', '❓'],
        6 => ['Baut die Kabelwege, bevor es losgeht', '🔌'],
        8 => ['Spielt Brettspiele in den Pausen', '🎲'],
        9 => ['Kaffee zuerst, dann Aim-Training', '☕'],
        11 => ['Technik-Nerd, fragt mich nach Netzwerken', '📡'],
        12 => ['Immer in Reihe B zu finden', '🪑'],
        14 => ['Nachtschicht-Spezialist', '🌙'],
        15 => ['Zeitrennen-Fan mit ruhiger Hand', '⏱'],
        18 => ['Sammelt Pokale und Aufkleber', '🏆'],
        21 => ['Streamt manchmal, spielt immer', '🎮'],
        24 => ['Seit der ersten Demo-LAN dabei', '🌟'],
    ];

    /** The member whose profile a moderator blocked. */
    public const int BLOCKED_MEMBER = 27;

    public function __construct(
        private readonly ShowcaseComments $comments,
        private readonly RoomResolver $rooms,
    ) {}

    /**
     * Profiles, walls and the blocked profile. Each part looks for what it
     * would add and does nothing when it is there.
     */
    public function setUp(ShowcaseContext $context): void
    {
        $this->enrichProfiles($context);
        $this->wallPosts($context);
        $this->blockProfile($context);
    }

    public function live(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        match ($showcase->stage) {
            ShowcaseStage::Live => $this->runningShoutbox($context, $showcase),
            ShowcaseStage::Concluded => $this->history($context, $showcase, [
                [Persona::Ben, 'Aufbau läuft, die Halle füllt sich schon.'],
                [12, 'Reihe B ist bezogen. Wer sitzt neben mir?'],
                [Persona::Clara, 'Infopoint ist besetzt, kommt vorbei, wenn etwas hakt.'],
                [Persona::David, 'Wir sind bereit für das Finale. Drückt uns die Daumen!'],
                [33, 'Wo gibt es den Kaffee? Ich habe die Bar nicht gefunden.'],
                [Persona::Anna, 'Neben dem Infopoint, links von der Bühne!'],
                [77, 'Was für ein Finale, danke an alle!'],
                [Persona::Ben, 'Gute Spiele, gute Leute. Bis zur nächsten Demo-LAN!'],
            ]),
            ShowcaseStage::Archived => $this->history($context, $showcase, [
                [Persona::Anna, 'Hallo zusammen, schön, dass ihr da seid.'],
                [6, 'Ich habe noch zwei Netzwerkkabel übrig, falls jemand eins braucht.'],
                [18, 'Wann geht es mit den Turnieren los?'],
                [Persona::Ben, 'Nach dem Briefing, Punkt zwei Uhr.'],
                [24, 'Super Stimmung, danke an die Orga!'],
            ]),
            default => null,
        };
    }

    /**
     * Gives the personas and some members a tagline, a status emoji and a
     * link, through the owner's own profile Action. A person who already
     * has either keeps it.
     */
    private function enrichProfiles(ShowcaseContext $context): void
    {
        $steam = [Persona::Anna->value => 'demo-anna', Persona::Ben->value => 'demo-ben', Persona::David->value => 'demo-david'];
        $emoji = [Persona::Anna->value => '🎮', Persona::Ben->value => '👑', Persona::Clara->value => '🤝', Persona::David->value => '🎯'];

        foreach (Persona::cases() as $persona) {
            if (! isset($emoji[$persona->value])) {
                continue;
            }

            $links = isset($steam[$persona->value]) ? ['steam' => $steam[$persona->value]] : ['discord' => 'clara.demo'];
            $this->profile($context, $context->persona($persona), $persona->tagline(), $emoji[$persona->value], $links);
        }

        foreach (self::MEMBER_PROFILES as $number => [$tagline, $statusEmoji]) {
            $this->profile($context, $this->member($context, $number), $tagline, $statusEmoji, $number === 21 ? ['twitch' => 'demo_stream_21'] : null);
        }
    }

    /**
     * @param  array<string, string>|null  $links
     */
    private function profile(ShowcaseContext $context, User $user, ?string $tagline, string $statusEmoji, ?array $links): void
    {
        if ($user->status_emoji !== null || ($user->social_links ?? []) !== []) {
            return;
        }

        $context->as('identity')->dispatch(UpdateOwnProfile::class, $user, new ProfileUpdateData(
            name: $user->name,
            email: $user->email,
            username: (string) $user->username,
            tagline: $user->tagline ?? $tagline,
            statusEmoji: $statusEmoji,
            socialLinks: $links,
            visibility: $user->profile_visibility->value,
            timezone: $user->timezone,
            listedInAttendees: $user->listed_in_attendees,
            showSeatPublicly: $user->show_seat_publicly,
            locale: $user->locale,
        ));
    }

    /**
     * Wall posts: visitors write, the owner answers. A wall that holds a
     * post already is left as it is.
     */
    private function wallPosts(ShowcaseContext $context): void
    {
        $brandId = (string) $context->brand()->getKey();
        $anna = $context->persona(Persona::Anna);
        $ben = $context->persona(Persona::Ben);
        $clara = $context->persona(Persona::Clara);
        $david = $context->persona(Persona::David);

        /** @var list<array{owner: User, posts: list<array{author: User, body: string, reply: array{0: User, 1: string}|null}>}> $walls */
        $walls = [
            ['owner' => $anna, 'posts' => [
                ['author' => $this->member($context, 3), 'body' => 'Danke für den Tipp mit dem Platz in Reihe B!', 'reply' => [$anna, 'Gerne! Bis bald in der Halle.']],
                ['author' => $this->member($context, 9), 'body' => 'Ich habe uns zwei Plätze nebeneinander gesichert. Kommst du auch?', 'reply' => null],
            ]],
            ['owner' => $ben, 'posts' => [
                ['author' => $clara, 'body' => 'Wie viele seid ihr in der 10er Reihe?', 'reply' => [$ben, 'Sechs sind fix, vier Plätze suchen wir noch.']],
                ['author' => $this->member($context, 12), 'body' => 'Habt ihr noch Platz im Clan? Ich spiele Rocket League.', 'reply' => null],
            ]],
            ['owner' => $clara, 'posts' => [
                ['author' => $context->persona(Persona::Hanna), 'body' => 'Danke für die Schicht am Einlass, das war ein Segen!', 'reply' => null],
                ['author' => $this->member($context, 18), 'body' => 'Wo finde ich dich am Infopoint?', 'reply' => [$clara, 'Rechts neben der Kaffeebar, ich winke.']],
            ]],
            ['owner' => $david, 'posts' => [
                ['author' => $ben, 'body' => 'Wann trainiert ihr für den CS2 Cup?', 'reply' => [$david, 'Donnerstags abends, komm gern vorbei.']],
                ['author' => $this->member($context, 15), 'body' => 'GG im letzten Match!', 'reply' => null],
            ]],
            ['owner' => $this->member($context, 3), 'posts' => [
                ['author' => $anna, 'body' => 'Rocket League 2on2? Ich suche noch einen Partner.', 'reply' => null],
            ]],
            ['owner' => $this->member($context, 6), 'posts' => [
                ['author' => $ben, 'body' => 'Du hast die Kabelwege letztes Mal gerettet. Danke!', 'reply' => null],
            ]],
            ['owner' => $this->member($context, 21), 'posts' => [
                ['author' => $this->member($context, 2), 'body' => 'Wann streamst du das nächste Mal?', 'reply' => [$this->member($context, 21), 'Am Wochenende aus der Halle.']],
            ]],
        ];

        foreach ($walls as $wall) {
            $exists = InteractionComment::query()
                ->where('module', 'community')
                ->where('subject_type', 'profile')
                ->where('subject_id', (string) $wall['owner']->getKey())
                ->exists();

            if ($exists) {
                continue;
            }

            $subject = $this->comments->subject('community', 'profile', (string) $wall['owner']->getKey(), $brandId);

            foreach ($wall['posts'] as $post) {
                $comment = $this->comments->post($context, $subject, $post['author'], $post['body']);

                if ($post['reply'] !== null) {
                    $this->comments->post($context, $subject, $post['reply'][0], $post['reply'][1], $comment);
                }
            }
        }
    }

    /**
     * One blocked profile, with the reason its owner is told.
     */
    private function blockProfile(ShowcaseContext $context): void
    {
        $member = $this->member($context, self::BLOCKED_MEMBER);
        $brandId = (string) $context->brand()->getKey();

        if (CommunityMember::query()->where('user_id', $member->getKey())->whereNotNull('hidden_at')->exists()) {
            return;
        }

        $context->as('community')->dispatch(
            HideProfile::class,
            (string) $member->getKey(),
            $brandId,
            'Wiederholt Werbung auf fremden Pinnwänden. Melde dich beim Support, wenn du die Sperre klären möchtest.',
            (string) $this->member($context, 1)->getKey(),
        );
    }

    private function runningShoutbox(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $room = $this->room($context, RoomSubjectKind::Event, (string) $showcase->event->getKey());

        if ($room === null || Message::query()->where('room_id', $room->getKey())->exists()) {
            return;
        }

        $pool = $this->participants($context, $showcase);
        $moderator = (string) $this->member($context, 1)->getKey();

        // Line number => author, body. The person at pool index 6 posts
        // advertising, one line of which is removed, and is muted.
        $lines = [
            [$context->persona(Persona::Anna), 'Moin zusammen, Platz ist bezogen. Wie ist das WLAN bei euch?'],
            [$pool[0], 'Läuft stabil, danke an die Technik!'],
            [$context->persona(Persona::Clara), 'Infopoint ist besetzt. Kommt vorbei, wenn etwas nicht läuft.'],
            [$context->persona(Persona::Ben), 'Clan Demo ist komplett. Wir sitzen in Reihe C.'],
            [$pool[1], 'Wer spielt heute Nacht noch Rocket League 2on2?'],
            [$pool[2], 'Ich suche noch einen Partner, melde dich!'],
            [$context->persona(Persona::David), 'Team David ist für das CS2-Halbfinale bereit.'],
            [$pool[3], 'Zeitrennen: Bestzeit 1:02.4. Schlag das!'],
            [$pool[6], 'Kauft jetzt günstige Skins auf example.invalid!'],
            [$context->persona(Persona::Hanna), 'Der Einlass bleibt bis Mitternacht offen, danach nur über den Seiteneingang.'],
            [$pool[4], 'Wo gibt es Ladekabel?'],
            [$context->persona(Persona::Clara), 'Am Infopoint liegen welche, einfach fragen.'],
            [$pool[6], 'Noch mehr Skins, noch günstiger: example.invalid!'],
            [$pool[5], 'Die Kaffeebar hat Nachschub, falls jemand sucht.'],
            [$context->persona(Persona::Anna), 'Pizza kommt in zehn Minuten, sagt die Bar.'],
            [$context->persona(Persona::David), 'Hat jemand den Serverstatus gesehen?'],
            [$pool[0], 'Der steht bei der Turnierleitung an der Tafel.'],
            [$context->persona(Persona::Ben), 'Danke! Wir sehen uns am Turnierdesk.'],
        ];

        $stored = [];
        $first = $showcase->startsAt()->addHours(2);
        $last = $context->clock()->realNow()->subMinutes(5);
        $span = max(60, $last->getTimestamp() - $first->getTimestamp());

        foreach ($lines as $index => [$author, $body]) {
            $moment = $first->addSeconds(intdiv($span * $index, max(1, count($lines) - 1)));

            $stored[] = $context->clock()->at($moment, fn () => $context->as('community')->dispatch(
                PostMessage::class,
                $room,
                (string) $author->getKey(),
                new PostMessageData($body),
            ));
        }

        // The first advertising line goes, the second stays, and the person
        // is muted for the rest of the event.
        $context->clock()->at($first->addSeconds(intdiv($span * 12, count($lines) - 1) + 60), function () use ($context, $room, $stored, $pool, $moderator): void {
            $context->as('community')->dispatch(RemoveMessage::class, $stored[8], $moderator, 'Werbung ist im Shoutbox nicht erlaubt.');
            $context->as('community')->dispatch(MuteParticipant::class, $room, (string) $pool[6]->getKey(), $moderator, 'Wiederholte Werbung im Shoutbox.', null);
        });

        $this->matchChat($context, $showcase);
    }

    /**
     * A few lines in the room of a match David's team plays, when
     * Competition has seeded one: the players of both teams talk about the
     * server and the map, as they would before kick-off.
     */
    public function matchChat(ShowcaseContext $context, ShowcaseEvent $showcase): void
    {
        $match = $this->davidsMatch($showcase);

        if ($match === null) {
            $context->note('community: match chat skipped, no running or scheduled match of Team David at the live edition (Competition slice).');

            return;
        }

        $room = $this->room($context, RoomSubjectKind::MatchRoom, (string) $match->getKey());

        if ($room === null || Message::query()->where('room_id', $room->getKey())->where('source', 'web')->exists()) {
            return;
        }

        $players = $this->players($match);
        $david = $context->persona(Persona::David);
        $others = $players->reject(fn (User $player): bool => $player->getKey() === $david->getKey())->values();

        if ($others->count() < 2) {
            return;
        }

        $now = $context->clock()->realNow();
        $lines = [
            [$david, 'Server ist bereit, wir sind in fünf Minuten am Tisch.'],
            [$others[0], 'Alles klar, wir auch. Wer wählt die Map?'],
            [$others[1], 'Wir würden Inferno nehmen. Passt das?'],
            [$others[0], 'Passt. Viel Glück euch!'],
            [$david, 'GL HF!'],
        ];

        foreach ($lines as $index => [$author, $body]) {
            $context->clock()->at($now->subMinutes(12 - 2 * $index), fn () => $context->as('community')->dispatch(
                PostMessage::class,
                $room,
                (string) $author->getKey(),
                new PostMessageData($body),
            ));
        }
    }

    /**
     * A short history in the event room, written under the event's own
     * clock. Entries are a persona or a member number; each stays at four
     * lines or fewer per person.
     *
     * @param  list<array{0: Persona|int, 1: string}>  $lines
     */
    private function history(ShowcaseContext $context, ShowcaseEvent $showcase, array $lines): void
    {
        $room = $this->room($context, RoomSubjectKind::Event, (string) $showcase->event->getKey());

        if ($room === null || Message::query()->where('room_id', $room->getKey())->exists()) {
            return;
        }

        foreach ($lines as $index => [$who, $body]) {
            $author = $who instanceof Persona ? $context->persona($who) : $this->member($context, $who);

            $context->clock()->at(
                $showcase->spread(ShowcasePhase::Live, $index, count($lines)),
                fn () => $context->as('community')->dispatch(PostMessage::class, $room, (string) $author->getKey(), new PostMessageData($body)),
            );
        }
    }

    private function room(ShowcaseContext $context, RoomSubjectKind $kind, string $subjectId): ?Room
    {
        $room = $this->rooms->ensure($kind, $subjectId, (string) $context->brand()->getKey());

        if ($room === null) {
            $context->note("community: no {$kind->value} room for {$subjectId} (module off or subject unknown), skipped.");
        }

        return $room;
    }

    /**
     * Seven accounts for the live shoutbox besides the personas: people the
     * door has checked in, when Admission seeded any, else the first
     * members. The seventh is the one who gets muted.
     *
     * @return list<User>
     */
    private function participants(ShowcaseContext $context, ShowcaseEvent $showcase): array
    {
        $personaIds = array_map(fn (Persona $persona): string => (string) $context->persona($persona)->getKey(), Persona::cases());
        $checkedIn = EventPresence::query()
            ->where('event_id', $showcase->event->getKey())
            ->where('checked_in', true)
            ->pluck('user_id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        /** @var Collection<int, User> $members */
        $members = $context->members()->values()->skip(1)->values();

        $admitted = $members->filter(fn (User $member): bool => in_array((string) $member->getKey(), $checkedIn, true) && ! in_array((string) $member->getKey(), $personaIds, true));
        $rest = $members->reject(fn (User $member): bool => $admitted->contains(fn (User $other): bool => $other->getKey() === $member->getKey()));

        return array_values($admitted->concat($rest)->take(7)->all());
    }

    private function davidsMatch(ShowcaseEvent $showcase): ?CompetitionMatch
    {
        $team = CompetitionTeam::query()->where('event_id', $showcase->event->getKey())->where('name', 'Team David')->first();

        if ($team === null) {
            return null;
        }

        $entrantIds = Entrant::query()->where('competition_team_id', $team->getKey())->pluck('id')->all();
        $matchIds = MatchSlot::query()->whereIn('entrant_id', $entrantIds)->pluck('competition_match_id')->all();

        return CompetitionMatch::query()
            ->whereIn('id', $matchIds)
            ->whereIn('state', [MatchState::Live, MatchState::Scheduled])
            ->whereIn('competition_id', Competition::query()->where('event_id', $showcase->event->getKey())->pluck('id')->all())
            ->orderBy('scheduled_at')
            ->first();
    }

    /**
     * The users on both sides of a match, captains first.
     *
     * @return Collection<int, User>
     */
    private function players(CompetitionMatch $match): Collection
    {
        $entrantIds = MatchSlot::query()->where('competition_match_id', $match->getKey())->whereNotNull('entrant_id')->pluck('entrant_id')->all();
        $teamIds = Entrant::query()->whereIn('id', $entrantIds)->pluck('competition_team_id')->all();
        $userIds = CompetitionTeamMember::query()->whereIn('competition_team_id', $teamIds)->orderBy('role')->orderBy('created_at')->pluck('user_id')->map(fn (mixed $id): string => (string) $id)->all();
        $order = array_flip($userIds);

        return User::query()->whereIn('id', $userIds)->get()
            ->sortBy(fn (User $user): int => $order[(string) $user->getKey()] ?? PHP_INT_MAX)
            ->values();
    }

    private function member(ShowcaseContext $context, int $number): User
    {
        return $context->members()->values()->get($number - 1) ?? $context->members()->firstOrFail();
    }
}
