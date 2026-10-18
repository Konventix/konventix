<?php

declare(strict_types=1);

namespace Konventix\Content\Support;

use Konventix\Content\Models\ContentEntry;
use Konventix\Messaging\Sending\SummariseMailWave;

/**
 * The editor's view of an announcement's mail wave (#354, spec §3 decision 8),
 * read through Messaging's Action — never its tables. A presenter the
 * controller asks after a Query has returned the entry; the wave key is the
 * one Messaging stores sends under (`entry:<id>`), and test sends carry their
 * own key (`entry:<id>:test`) and are not counted.
 */
final class AnnouncementMailWave
{
    public function __construct(private readonly SummariseMailWave $summarise) {}

    public static function keyFor(ContentEntry $entry): string
    {
        return 'entry:'.$entry->getKey();
    }

    /**
     * @return array<string, mixed>
     */
    public function summaryFor(ContentEntry $entry): array
    {
        return $this->summarise->handle($entry->brand_id, self::keyFor($entry))->toArray();
    }
}
