<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Invoice;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The invoices whose archived PDF a person may download from the console
 * (ADR-0031): the brands in the console scope, under `ViewInvoices`, the
 * capability `InvoiceDocumentController` gated on. An invoice of another
 * brand is absent, so the controller's `findOrFail()` answers 404.
 *
 * Argument `[0]` is the list of brand ULIDs (the console passes
 * `ConsoleScope::brandIds()`): the list is the row authorization (ADR-0015
 * "Reads"), an empty list reads nothing. Escapes `BrandScope` because the
 * admin host resolves no brand (ADR-0029).
 *
 * @implements Query<Invoice>
 */
final class InvoicesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewInvoices;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return Invoice::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
