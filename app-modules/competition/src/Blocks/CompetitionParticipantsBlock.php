<?php

declare(strict_types=1);

namespace Konventix\Competition\Blocks;

use Konventix\Competition\Blocks\Concerns\ReadsStoredBlockPayload;
use Konventix\Competition\Data\Blocks\CompetitionParticipantsBlockData;
use Konventix\Competition\Data\Blocks\CompetitionParticipantsBlockResolvedData;
use Konventix\Platform\Blocks\BlockEditorTarget;
use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\ProvidesEditorContext;
use Konventix\Platform\Blocks\ResolvesBlockProps;
use Konventix\Platform\Blocks\ViewerIndependent;
use Spatie\LaravelData\Data;

/**
 * The "Participants" page block (D-CMP-46): the teams entered in one
 * competition, and under each team's name its players — the "who is in" list
 * a LAN party reads before deciding to sign up.
 *
 * **It shows no more than the competition's public page does, and less than
 * it prints.** The rows are the page's: the entries that hold a slot
 * (incomplete, registered, checked in), never a withdrawn or disqualified one,
 * and the team name as the team chose it. The page prints each player's
 * display name; this block prints the *handle* (ADR-0065: a participant
 * surface shows the username the person chose to be known by, and the real
 * name stays in the console and on documents) through the same
 * `Support\ParticipantHandles` the competition and team pages use — a person
 * without a handle is a neutral "Player", the profile link exists only where
 * Community is active and a guest may open the profile (the rendering is
 * shared, so it is the guest's) — and leaves the e-mail, the account's ULID,
 * the invite code and the interest list's notes out of the props entirely. An
 * entry is a deliberate public act — the captain enters the team under a name
 * and the roster is on the page — so ADR-0064's attendee opt-in (consent to
 * be listed as *attending an event*) is a different question and does not
 * apply; the organizer may still switch the players off and list team names
 * only.
 *
 * Viewer-independent (D-PLT-15). It flips on no clock: an entry arriving or
 * leaving shows within the shared rendering's window, and the competition's
 * page, one click away, is live.
 */
final class CompetitionParticipantsBlock implements BlockType, HasBlockEditor, ProvidesEditorContext, ResolvesBlockProps, ViewerIndependent
{
    use ReadsStoredBlockPayload;

    public const string KEY = 'competition-participants';

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'competition';
    }

    public function component(): string
    {
        return 'competition/blocks/CompetitionParticipantsBlock';
    }

    public function dataClass(): string
    {
        return CompetitionParticipantsBlockData::class;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolve(array $data): array
    {
        $reader = app(CompetitionBlockReader::class);
        $found = $reader->listedCompetition($this->stringOf($data, 'competitionId'));

        if ($found === null) {
            return CompetitionParticipantsBlockResolvedData::notFound()->toArray();
        }

        [$competition, $event] = $found;
        $showMembers = $this->flagOf($data, 'showMembers', true);
        $list = $reader->participants($competition, $showMembers);
        $card = $reader->card($competition, $event);

        return new CompetitionParticipantsBlockResolvedData(
            found: true,
            heading: $this->optionalTextOf($data, 'heading') ?? $competition->name,
            competitionName: $competition->name,
            competitionUrl: $card->url,
            teamSize: $card->teamSize,
            entrants: $card->entrants,
            maxEntrants: $competition->max_entrants,
            showMembers: $showMembers,
            teams: $list['teams'],
            more: $list['more'],
        )->toArray();
    }

    public function editorContext(BlockEditorTarget $target): ?Data
    {
        return app(CompetitionBlockOptions::class)->for($target);
    }

    public function label(): string
    {
        return __('Participants');
    }

    public function editorComponent(): string
    {
        return 'competition/blocks/editors/CompetitionParticipantsEditor';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultData(): array
    {
        return ['competitionId' => '', 'heading' => null, 'showMembers' => true];
    }
}
