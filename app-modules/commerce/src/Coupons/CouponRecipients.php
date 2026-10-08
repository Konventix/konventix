<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Konventix\Platform\Audience\EventAudience;
use Konventix\Platform\Users\UserDirectory;

/**
 * Who personal codes go to (coupons spec §9): a pasted address list matched
 * to accounts — an address without an account is reported, never invited
 * (D-CPN-07) — and an event's audience (R7). The brand membership check is
 * `IssuePersonalCouponCodes`' own; this only translates.
 *
 * Addresses are matched one by one through `UserDirectory::search()` with
 * an exact, case-insensitive comparison of the result — the directory has
 * no address lookup, and a pasted list is capped at `MAX_EMAILS`.
 */
final class CouponRecipients
{
    public const int MAX_EMAILS = 500;

    public function __construct(private readonly UserDirectory $directory) {}

    /**
     * Every non-empty token, lower-cased, once. Commas, semicolons and any
     * whitespace separate.
     *
     * @return list<string>
     */
    public static function splitEmails(string $text): array
    {
        $tokens = preg_split('/[\s,;]+/u', mb_strtolower(trim($text))) ?: [];

        return array_values(array_unique(array_filter($tokens, fn (string $token): bool => $token !== '')));
    }

    /**
     * @param  list<string>  $emails
     * @return array{userIds: list<string>, unmatched: list<string>}
     */
    public function fromEmails(string $brandId, array $emails): array
    {
        $userIds = [];
        $unmatched = [];

        foreach (array_slice($emails, 0, self::MAX_EMAILS) as $email) {
            $match = null;

            if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                foreach ($this->directory->search($email, [$brandId], 5) as $candidate) {
                    if (mb_strtolower($candidate['email']) === $email) {
                        $match = $candidate['id'];

                        break;
                    }
                }
            }

            if ($match === null) {
                $unmatched[] = $email;
            } else {
                $userIds[] = $match;
            }
        }

        return ['userIds' => array_values(array_unique($userIds)), 'unmatched' => $unmatched];
    }

    /**
     * @param  list<string>  $eventIds  already checked to belong to the brand
     * @return list<string>
     */
    public function fromEvents(array $eventIds): array
    {
        $ids = [];
        $audience = app(EventAudience::class);

        foreach ($eventIds as $eventId) {
            array_push($ids, ...$audience->userIdsFor($eventId));
        }

        return array_values(array_unique($ids));
    }
}
