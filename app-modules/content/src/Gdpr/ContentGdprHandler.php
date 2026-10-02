<?php

declare(strict_types=1);

namespace Konventix\Content\Gdpr;

use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Content\Models\Author;

/**
 * Content's contribution to GDPR export and deletion.
 *
 * Deletion drops the author read model's display name and handle, the only
 * personal data this module stores rather than references. Comments, likes
 * and reports are Platform's since ADR-0076; its handler owns them.
 */
final class ContentGdprHandler implements GdprHandler
{
    public function module(): string
    {
        return 'content';
    }

    public function exportFor(SubjectRef $subject): array
    {
        if (! $subject->isAccountBacked()) {
            return [];
        }

        $subjectId = $subject->userId;

        return [
            'display_name' => Author::query()->whereKey($subjectId)->value('display_name'),
            'username' => Author::query()->whereKey($subjectId)->value('username'),
        ];
    }

    public function delete(SubjectRef $subject, DeletionMode $mode): void
    {
        if (! $subject->isAccountBacked()) {
            return;
        }

        $subjectId = $subject->userId;

        // The read model row survives with its ULID so an author reference still
        // resolves — a tombstone, like everywhere else. The handle
        // goes with it (ADR-0065 point 5): Identity frees it on
        // anonymization, and a stale one here would print — or link to —
        // whoever takes it next.
        Author::query()->whereKey($subjectId)->update(['display_name' => 'Deleted account', 'username' => null]);
    }
}
