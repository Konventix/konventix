<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The credit notes whose archived PDF a person may download from the
 * console (ADR-0031, ADR-0048 point 2). Gated on `ViewInvoices`, the
 * capability invoice PDFs use: ADR-0045's Shop Manager, which views orders
 * but does not invoice, does not download credit notes (spec §5.2). A credit note of another brand is absent, so
 * `findOrFail()` answers 404.
 *
 * Argument `[0]` is the list of brand ULIDs (the console passes
 * `ConsoleScope::brandIds()`): the list is the row authorization (ADR-0015
 * "Reads"), an empty list reads nothing. Escapes `BrandScope` because the
 * admin host resolves no brand (ADR-0029).
 *
 * @implements Query<CreditNote>
 */
final class CreditNotesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewInvoices;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return CreditNote::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
