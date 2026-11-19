<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Who is looking at a competition page, and which calls to action that
 * leaves them (design §10: "the entry / interest / join-by-code
 * call-to-actions for a logged-in eligible person").
 *
 * Every flag is a courtesy to the page. The Actions behind the buttons
 * decide again, and a refusal comes back as a form error.
 */
#[TypeScript]
final class CompetitionViewerData extends Data
{
    /**
     * @param  array<int, TeamOptionData>  $enterableTeams
     */
    public function __construct(
        public readonly bool $signedIn,
        /** A ticket in one's own name for the event (§5.1, D-CMP-40). */
        public readonly bool $eligible,
        /** The name of the viewer's team in this competition, if it is in. */
        public readonly ?string $enteredTeamName,

        /** @var array<int, TeamOptionData> teams the viewer captains and could enter */
        #[DataCollectionOf(TeamOptionData::class)]
        public readonly array $enterableTeams,
        public readonly bool $interested,
        /** A leaderboard score form for the viewer's own entrant (§8.3). */
        public readonly bool $canSubmitScore,
        /**
         * The discipline requires a linked account (§5.6) and the viewer has
         * not linked it, so the page links to the account settings.
         */
        public readonly bool $missingLinkedAccount = false,
        /** The viewer's own active entrant, for the proof upload on a leaderboard score (#322). */
        public readonly ?string $entrantId = null,
        /**
         * A ticket the viewer bought for the event and nobody is named on,
         * while they hold none (D-CMP-49): the panel offers "Dieses Ticket
         * mir zuweisen" through Admission's `admission.holder.store`.
         */
        public readonly ?string $unnamedTicketId = null,
        /**
         * The invite code of the team the viewer entered with, for its captain
         * only (#804): before the event the hub, which links "My tournaments",
         * does not exist yet, so the page that took the entry hands the
         * captain what the teammates need. Null for everyone else.
         */
        public readonly ?string $teamInviteCode = null,
        /** The join link that carries that code (`JoinLink`), captain only (#804). */
        public readonly ?string $teamJoinUrl = null,
    ) {}
}
