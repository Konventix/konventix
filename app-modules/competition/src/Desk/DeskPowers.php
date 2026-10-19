<?php

declare(strict_types=1);

namespace Konventix\Competition\Desk;

use Konventix\Competition\Enums\Permission;
use Konventix\Platform\Authorization\Actor;

/**
 * What a console user may do at the tournament desk (design §9; ADR-0015
 * step 4, R25), in one place: the desk page, the board, the chat inbox, the
 * proof route and the desk channel all ask here rather than each asking a
 * gate. Page-wide flags (R3): the desk's Actions take matches, stages and
 * entrants, not the competition on the page. Community's moderation
 * capability is named by string (ADR-0004).
 */
final readonly class DeskPowers
{
    public const string MODERATE_COMMUNITY = 'community.moderate-community';

    public function __construct(
        public bool $checkInEntrants,
        public bool $recordResults,
        public bool $correctResults,
        public bool $manageSchedule,
        public bool $manageCompetitions,
        public bool $moderateRooms,
    ) {}

    public static function of(Actor $actor): self
    {
        return new self(
            checkInEntrants: $actor->can(Permission::CheckInEntrants),
            recordResults: $actor->can(Permission::RecordResults),
            correctResults: $actor->can(Permission::CorrectResults),
            manageSchedule: $actor->can(Permission::ManageSchedule),
            manageCompetitions: $actor->can(Permission::ManageCompetitions),
            moderateRooms: $actor->can(self::MODERATE_COMMUNITY),
        );
    }

    /** Nobody's powers: what a desk built without a console user shows. */
    public static function none(): self
    {
        return new self(false, false, false, false, false, false);
    }

    /** §9: the desk page opens for any of its four capabilities. */
    public function opensDesk(): bool
    {
        return $this->checkInEntrants || $this->recordResults || $this->correctResults || $this->manageSchedule;
    }

    /** Spec A7.2: the chat inbox is the desk's (record) and the moderators'. */
    public function opensChatInbox(): bool
    {
        return $this->recordResults || $this->moderateRooms;
    }

    /** #322: the two capabilities that look at proofs to decide. */
    public function opensProofs(): bool
    {
        return $this->recordResults || $this->correctResults;
    }
}
