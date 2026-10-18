<?php

declare(strict_types=1);

namespace Konventix\Platform\Tests\Fixtures\Dashboard;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Dashboard\AttentionItem;
use Konventix\Platform\Dashboard\AttentionProvider;

/** Answers the items it was built with, read "through" DiagnosticsFixtureQuery. */
final readonly class FixedAttentionProvider implements AttentionProvider
{
    /**
     * @param  list<AttentionItem>  $items
     */
    public function __construct(private array $items, private string $module = 'platform') {}

    public function module(): string
    {
        return $this->module;
    }

    public function query(): string
    {
        return DiagnosticsFixtureQuery::class;
    }

    public function items(Actor $actor, array $brandIds): array
    {
        return $this->items;
    }
}
