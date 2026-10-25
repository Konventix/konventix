<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Operations;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\AssignRoleToUser;
use Konventix\Platform\Models\Role;

/**
 * The showcase's support desk: the one account that answers requests, writes
 * the internal notes and takes assignments (STORY.md names no staff persona,
 * and the real organisers are added to the brand after the seed).
 *
 * It is the second bulk member, holding the brand's default role "Support
 * Desk" (ADR-0045, `support.desk`: view and triage requests, see reporter
 * contacts). Support only records the author as an account ULID and the
 * console prints ULIDs, so the member's own name never shows up in a thread;
 * the role is what makes the assignee picker (`TriageHolders`) accept the
 * account. The assignment goes through Platform's `AssignRoleToUser` like
 * the personas' roles do, and is a no-op when the member already holds it.
 */
final class OperationsStaff
{
    /** The bulk member who plays the support desk (member 002). */
    public const int MEMBER_NUMBER = 2;

    public const string ROLE_KEY = 'support.desk';

    private ?User $desk = null;

    private bool $deskHoldsRole = false;

    /**
     * The desk account, with its role assigned. Null when the run has fewer
     * members than {@see self::MEMBER_NUMBER} (never in a showcase run).
     */
    public function desk(ShowcaseContext $context): ?User
    {
        if ($this->desk !== null) {
            return $this->desk;
        }

        /** @var User|null $member */
        $member = $context->members()->get(self::MEMBER_NUMBER - 1);

        if ($member === null) {
            return null;
        }

        $role = Role::query()
            ->where('brand_id', $context->brand()->getKey())
            ->where('default_key', self::ROLE_KEY)
            ->first();

        if ($role === null) {
            $context->note('operations: the support desk has no role to hold, "'.self::ROLE_KEY.'" is missing on the brand; requests are not assigned.');
        } else {
            $context->as('platform')->dispatch(AssignRoleToUser::class, $role, (string) $member->getKey());
            $this->deskHoldsRole = true;
        }

        return $this->desk = $member;
    }

    /** Whether the desk may be handed a request (it holds the triage role). */
    public function canBeAssigned(ShowcaseContext $context): bool
    {
        $this->desk($context);

        return $this->deskHoldsRole;
    }
}
