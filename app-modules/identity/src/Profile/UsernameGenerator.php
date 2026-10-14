<?php

declare(strict_types=1);

namespace Konventix\Identity\Profile;

use Illuminate\Support\Str;
use Konventix\Identity\Models\User;

/**
 * Derives a free handle from a display name (ADR-0051 §3). The database's
 * unique index on lower(username) is the final guard; this class only makes
 * collisions unlikely, it does not lock. Since 2026-09-02 (#143) signup asks
 * the person for their handle; this generator serves factories, seeders and
 * the migration backfill.
 */
final class UsernameGenerator
{
    /**
     * 3-32 characters: letters of either case, digits, and `-`, `_`, `.`
     * inside; first and last a letter or digit, and never two of `-_.` in a
     * row (no `a..b`, no `a_-b`). Widened 2026-10-14 from lowercase, digits
     * and hyphens: imported players kept asking for their capitals and
     * underscores. All of it is URL-safe for `/u/{username}`; uniqueness and
     * the reserved list stay case-insensitive (lower(username) index,
     * `ProfileValidationRules::usernameRules()`). This generator still emits
     * only lowercase and hyphens, which the wider format accepts.
     */
    public const string FORMAT = '/^(?!.*[._-]{2})[A-Za-z0-9](?:[A-Za-z0-9._-]{1,30}[A-Za-z0-9])$/';

    /** @var list<string> */
    public const array RESERVED = ['admin', 'konventix', 'operator', 'api', 'www'];

    public function generate(string $displayName): string
    {
        $base = (string) Str::of($displayName)->ascii()->lower()
            ->replaceMatches('/[^a-z0-9]+/', '-')->trim('-')->substr(0, 24)->trim('-');

        if (strlen($base) < 3) {
            $base = 'member';
        }

        $candidate = $base;
        $suffix = 2;

        while (in_array($candidate, self::RESERVED, true) || $this->taken($candidate)) {
            $candidate = $base.'-'.$suffix++;
        }

        return $candidate;
    }

    private function taken(string $candidate): bool
    {
        return User::query()->whereRaw('lower(username) = ?', [$candidate])->exists();
    }
}
