<?php

declare(strict_types=1);

namespace Konventix\Platform\Search;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

/**
 * SQL text for the query builder's raw methods, built by the search from fixed
 * text and identifiers the grammar has already quoted. The builder types its raw
 * methods as literal strings, which dynamic column names can never be; an
 * `Expression` is what it accepts instead. A value typed by a person is never
 * part of the text: it travels as a binding.
 */
final readonly class SearchSql implements Expression
{
    public function __construct(private string $sql) {}

    public function getValue(Grammar $grammar): string
    {
        return $this->sql;
    }
}
