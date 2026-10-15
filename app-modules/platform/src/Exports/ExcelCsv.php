<?php

declare(strict_types=1);

namespace Konventix\Platform\Exports;

/**
 * The CSV dialect the console's exports share (#103): what German Excel opens
 * correctly — a UTF-8 byte order mark (otherwise umlauts turn to mojibake) and
 * `;`, its list separator (otherwise everything lands in one column) — and a
 * guard for text a guest typed.
 */
final class ExcelCsv
{
    public const string BOM = "\xEF\xBB\xBF";

    public const string DELIMITER = ';';

    /**
     * @param  resource  $out
     */
    public static function begin($out): void
    {
        fwrite($out, self::BOM);
    }

    /**
     * @param  resource  $out
     * @param  list<string|int|float|null>  $row
     */
    public static function put($out, array $row): void
    {
        fputcsv($out, $row, self::DELIMITER, escape: '\\');
    }

    /**
     * A text somebody typed (a name) must not run as a formula when the sheet
     * is opened: a leading `=`, `+`, `-`, `@`, tab or carriage return gets a
     * quote in front.
     */
    public static function cell(?string $value): string
    {
        $value ??= '';

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
