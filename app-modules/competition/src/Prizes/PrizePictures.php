<?php

declare(strict_types=1);

namespace Konventix\Competition\Prizes;

use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\MediaLibrary;

/**
 * The one place Competition turns a media ULID into a URL (competition
 * sponsors and prizes design §5, ruling R5): a prize picture is a library
 * image an organizer picked, never a proof. `MediaAccess::Library` makes the
 * library answer null for anything else — a proof is protected media and is
 * reached only through its own routes (#322, ADR-0077) — so the architecture
 * test allows this file and no other, and checks it keeps saying so. An id
 * the library no longer serves maps to null: the card shows no picture.
 */
final class PrizePictures
{
    public function __construct(private readonly MediaLibrary $library) {}

    /**
     * @param  list<string>  $mediaIds
     * @return array<string, string|null>
     */
    public function urlsOf(array $mediaIds): array
    {
        $ids = array_values(array_unique($mediaIds));

        return $ids === [] ? [] : $this->library->urlsFor($ids, null, MediaAccess::Library);
    }
}
