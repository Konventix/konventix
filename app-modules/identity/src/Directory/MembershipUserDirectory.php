<?php

declare(strict_types=1);

namespace Konventix\Identity\Directory;

use Illuminate\Support\Facades\DB;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Users\UserDirectory;

/**
 * Answers Platform's `UserDirectory` from `users` and `brand_memberships`
 * (ADR-0004, #377). Stateless; it escapes `BrandScope` itself because the
 * console runs on the admin host, where the scope reads nothing
 * (`.ai/rules/app-modules-src.md`).
 */
final class MembershipUserDirectory implements UserDirectory
{
    public function search(string $term, ?array $brandIds, int $limit = 10): array
    {
        $term = trim($term);

        if ($term === '' || $brandIds === []) {
            return [];
        }

        $pattern = $this->likePattern($term);
        $usernamePattern = $this->likePattern(str_starts_with($term, '@') ? substr($term, 1) : $term);

        return array_values(User::query()
            ->when($brandIds !== null, fn ($query) => $query->whereIn(
                'id',
                BrandMembership::withoutBrandScope()->whereIn('brand_id', $brandIds)->select('user_id'),
            ))
            ->where(function ($inner) use ($pattern, $usernamePattern): void {
                $inner->where('name', 'ilike', $pattern)
                    ->orWhere('email', 'ilike', $pattern)
                    ->orWhere('username', 'ilike', $usernamePattern);
            })
            ->orderBy('name')
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'name', 'email', 'username'])
            ->map(static fn (User $user): array => [
                'id' => (string) $user->getKey(),
                'name' => (string) $user->name,
                'email' => (string) $user->email,
                'username' => (string) $user->username,
            ])
            ->all());
    }

    private function likePattern(string $term): string
    {
        return '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
    }

    public function namesFor(array $ids, ?array $brandIds = null): array
    {
        if ($ids === [] || $brandIds === []) {
            return [];
        }

        $names = [];

        $users = User::query()
            ->whereIn('id', $ids)
            ->when($brandIds !== null, fn ($query) => $query->whereIn(
                'id',
                BrandMembership::withoutBrandScope()->whereIn('brand_id', $brandIds)->select('user_id'),
            ))
            ->get(['id', 'name', 'email', 'username']);

        foreach ($users as $user) {
            $names[(string) $user->getKey()] = [
                'name' => (string) $user->name,
                'email' => (string) $user->email,
                'username' => (string) $user->username,
            ];
        }

        return $names;
    }

    public function idsForEmails(array $emails, ?array $brandIds): array
    {
        $emails = array_values(array_unique(array_map(mb_strtolower(...), $emails)));

        if ($emails === [] || $brandIds === []) {
            return [];
        }

        $found = [];

        foreach (array_chunk($emails, 1000) as $chunk) {
            $users = User::query()
                ->whereIn(DB::raw('lower(email)'), $chunk)
                ->when($brandIds !== null, fn ($query) => $query->whereIn(
                    'id',
                    BrandMembership::withoutBrandScope()->whereIn('brand_id', $brandIds)->select('user_id'),
                ))
                ->get(['id', 'email']);

            foreach ($users as $user) {
                $found[mb_strtolower((string) $user->email)] = (string) $user->getKey();
            }
        }

        return $found;
    }

    public function handlesFor(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return User::query()
            ->whereIn('id', $ids)
            ->whereNotNull('username')
            ->pluck('username', 'id')
            ->map(static fn (mixed $username): string => (string) $username)
            ->all();
    }
}
