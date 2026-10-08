<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Illuminate\Validation\ValidationException;
use Konventix\Platform\Audience\EventAudience;
use Konventix\Platform\Users\UserDirectory;

/**
 * Who personal codes go to (coupons spec §9): a pasted address list matched
 * to accounts — an address without an account is reported, never invited
 * (D-CPN-07) — and an event's audience (R7). The brand membership check is
 * `IssuePersonalCouponCodes`' own; this only translates.
 *
 * Addresses are matched in one query through `UserDirectory::idsForEmails()`
 * (exact, case-insensitive, brand members only); a pasted list longer than
 * `MAX_EMAILS` is refused, never cut.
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
        if (count($emails) > self::MAX_EMAILS) {
            throw ValidationException::withMessages(['emails' => __('Paste at most :max addresses at once.', ['max' => self::MAX_EMAILS])]);
        }

        $valid = array_values(array_filter($emails, fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false));
        $found = array_change_key_case($this->directory->idsForEmails($valid, [$brandId]), CASE_LOWER);
        $userIds = [];
        $unmatched = [];

        foreach ($emails as $email) {
            if (isset($found[$email])) {
                $userIds[] = $found[$email];
            } else {
                $unmatched[] = $email;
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
