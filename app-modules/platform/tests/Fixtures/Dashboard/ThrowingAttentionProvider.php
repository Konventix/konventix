<?php

declare(strict_types=1);

namespace Konventix\Platform\Tests\Fixtures\Dashboard;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Dashboard\AttentionProvider;
use RuntimeException;

/** A provider whose read breaks: the registry's failure guard must hold. */
final class ThrowingAttentionProvider implements AttentionProvider
{
    public function module(): string
    {
        return 'platform';
    }

    public function query(): string
    {
        return DiagnosticsFixtureQuery::class;
    }

    public function items(Actor $actor, array $brandIds): array
    {
        throw new RuntimeException('Attention fixture failed.');
    }
}
