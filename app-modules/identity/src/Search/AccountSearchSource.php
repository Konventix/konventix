<?php

declare(strict_types=1);

namespace Konventix\Identity\Search;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Identity\Queries\AccountsInScopeQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Search\LikeTerm;
use Konventix\Platform\Search\SearchRequest;
use Konventix\Platform\Search\SearchResult;
use Konventix\Platform\Search\SearchSource;

/**
 * Accounts in the console search (#677, D-SRC-06): name, username and e-mail for
 * whoever may read the Users list (`identity.view-users`), and a hit shows what
 * that list shows: the name, the address with its "unverified" or
 * "undeliverable" note, and the account state.
 *
 * Read through `AccountsInScopeQuery`, the finder of the account page, and not
 * `UsersAdminQuery`, which skips the membership tie (ADR-0016): the list's query
 * would offer accounts the edit page then answers with 404, or accounts known
 * only to another operator. Every row therefore links to a page the person can
 * open. All rows carry personal data (`personal: true`), so a search that
 * returns one is audited (D-SRC-07).
 *
 * Accounts are operator-global. When the person narrowed the search to a part
 * of their reach (one picked brand), only accounts with a membership on those
 * brands are found, as the list's brand filter does.
 */
final class AccountSearchSource implements SearchSource
{
    public function module(): string
    {
        return 'identity';
    }

    public function type(): string
    {
        return 'account';
    }

    public function query(): string
    {
        return AccountsInScopeQuery::class;
    }

    public function results(Actor $actor, SearchRequest $request): array
    {
        $accounts = app(ActionDispatcher::class)->as($actor)->query(AccountsInScopeQuery::class);
        $reach = app(ConsoleScope::class)->brandIds();

        if (array_diff($reach, $request->brandIds) !== []) {
            $accounts->whereIn(
                (new User)->qualifyColumn('id'),
                BrandMembership::withoutBrandScope()->whereIn('brand_id', $request->brandIds)->select('user_id'),
            );
        }

        // The list matches the username without its `@`.
        $username = ltrim($request->term, '@');
        $table = (new User)->getTable();

        $matching = ["{$table}.name", "{$table}.email"];

        // Accent-insensitive, with a fuzzy second pass on the name only
        // (LikeTerm); the best matches first, then by name.
        $rows = LikeTerm::rank($accounts->where(function (Builder $inner) use ($request, $username, $table, $matching): void {
            LikeTerm::addMatches($inner, $request->term, $matching);

            if (Str::isUlid($request->term)) {
                $inner->orWhereKey(Str::lower($request->term));
            }

            if ($username !== '') {
                LikeTerm::addMatches($inner, $username, ["{$table}.username"]);
            }
        }), $request->term, $matching)
            ->orderBy("{$table}.name")
            ->limit($request->limit)
            ->get();

        $label = __('Users');

        $results = [];

        foreach ($rows as $user) {
            $results[] = new SearchResult(
                id: (string) $user->getKey(),
                type: $this->type(),
                typeLabel: $label,
                title: $user->name,
                url: route('admin.users.edit', $user->getKey(), absolute: false),
                subtitle: $this->subtitle($user),
                badge: $this->stateLabel($user->state),
                badgeState: $user->state === AccountState::Active ? SearchResult::STATE_OK : SearchResult::STATE_DANGER,
                personal: true,
                exact: $user->getKey() === strtolower($request->term) || strcasecmp($user->email, $request->term) === 0,
            );
        }

        return $results;
    }

    /** The Users list's second line (`userColumns()`). */
    private function subtitle(User $user): string
    {
        if ($user->isEmailUndeliverable()) {
            return "{$user->email} · ".__('undeliverable');
        }

        return $user->hasVerifiedEmail() ? $user->email : "{$user->email} · ".__('unverified');
    }

    private function stateLabel(AccountState $state): string
    {
        return match ($state) {
            AccountState::Active => __('Active'),
            AccountState::Locked => __('Account locked'),
            AccountState::Anonymized => __('Anonymized'),
            AccountState::Merged => __('Merged'),
        };
    }
}
