<?php

declare(strict_types=1);

namespace Konventix\Platform\Users;

/**
 * Who the console may name, for screens that carry account ULIDs (#377).
 * Platform never imports Identity's User or BrandMembership (ADR-0004), so
 * Identity binds this in its provider; answers are plain arrays.
 *
 * Lives in a domain namespace beside `Brands\BrandMemberLookup` and
 * `Locales\UserLocaleLookup`, the other lookups Identity answers.
 *
 * Bound as a plain class: an implementation must capture no scoped binding
 * (`.ai/rules/providers.md`).
 */
interface UserDirectory
{
    /**
     * Accounts whose name, email or username contains the term, in name order.
     * A leading @ is ignored for the username.
     *
     * `$brandIds` is the searcher's reach: only accounts holding a
     * membership of one of those brands are answered; `null` means every
     * account (an operator user). An empty list answers nothing.
     *
     * @param  list<string>|null  $brandIds
     * @return list<array{id: string, name: string, email: string, username: string}>
     */
    public function search(string $term, ?array $brandIds, int $limit = 10): array;

    /**
     * Display data for the given account ULIDs, keyed by id. An id whose
     * account no longer exists, or — when `$brandIds` is given — that holds
     * no membership of one of those brands, is absent from the answer, so a
     * caller shows the bare ULID and leaks no name or email beyond its reach.
     * `null` means every account.
     *
     * @param  list<string>  $ids
     * @param  list<string>|null  $brandIds
     * @return array<string, array{name: string, email: string, username: string}>
     */
    public function namesFor(array $ids, ?array $brandIds = null): array;

    /**
     * Accounts whose e-mail equals one of the given addresses exactly, case
     * ignored, restricted like `search()` to `$brandIds` (`null` = every
     * account). Keyed by the lower-cased address; one query for the batch.
     *
     * @param  list<string>  $emails
     * @param  list<string>|null  $brandIds
     * @return array<string, string> lower-cased address => account id
     */
    public function idsForEmails(array $emails, ?array $brandIds): array;

    /**
     * The public handle (ADR-0065) of each given account, keyed by id. An id
     * whose account no longer exists is absent; the caller renders "deleted
     * account". Handles only — a public page never receives a name.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function handlesFor(array $ids): array;
}
