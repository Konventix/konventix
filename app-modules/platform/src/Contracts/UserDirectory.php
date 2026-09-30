<?php

declare(strict_types=1);

namespace Konventix\Platform\Contracts;

/**
 * Who the console may name, for screens that carry account ULIDs (#377).
 * Platform never imports Identity's User or BrandMembership (ADR-0004), so
 * Identity binds this in its provider; answers are plain arrays.
 *
 * Bound as a plain class: an implementation must capture no scoped binding
 * (`.ai/rules/providers.md`).
 */
interface UserDirectory
{
    /**
     * Accounts whose name or email contains the term, in name order.
     *
     * `$brandIds` is the searcher's reach: only accounts holding a
     * membership of one of those brands are answered; `null` means every
     * account (an operator user). An empty list answers nothing.
     *
     * @param  list<string>|null  $brandIds
     * @return list<array{id: string, name: string, email: string}>
     */
    public function search(string $term, ?array $brandIds, int $limit = 10): array;

    /**
     * Display data for the given account ULIDs, keyed by id. An id whose
     * account no longer exists is absent from the answer. Deliberately not
     * narrowed to a reach: the caller already holds the ids (role members).
     *
     * @param  list<string>  $ids
     * @return array<string, array{name: string, email: string}>
     */
    public function namesFor(array $ids): array;
}
