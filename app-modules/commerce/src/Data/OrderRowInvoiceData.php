<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** The invoice stub on an {@see OrderRowData}: enough to name it and offer its PDF. */
#[TypeScript]
final class OrderRowInvoiceData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $number,
        public readonly string $dueOn,
        public readonly bool $documentReady,
    ) {}
}
