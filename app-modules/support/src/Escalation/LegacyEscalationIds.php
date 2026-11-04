<?php

declare(strict_types=1);

namespace Konventix\Support\Escalation;

/**
 * The id lists of 0.36's `support_request_escalations` (`notified_user_ids`,
 * `skipped_user_ids`) as the query builder hands them over: jsonb as a JSON
 * string. Since #649 AP4 those rows are the escalation's rollback copy
 * (until 0.39.0), read and rewritten only by the account merge and the GDPR
 * erasure — with the query builder, because the model went with the code
 * that used it.
 */
final class LegacyEscalationIds
{
    /**
     * @return list<string>
     */
    public static function fromJson(mixed $json): array
    {
        $ids = is_string($json) ? json_decode($json, true) : null;

        return is_array($ids) ? array_values(array_filter($ids, is_string(...))) : [];
    }
}
