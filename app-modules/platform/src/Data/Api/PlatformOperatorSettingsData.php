<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Enums\DateFormat;
use Konventix\Platform\Enums\TimeFormat;
use Konventix\Platform\Models\Operator;
use Spatie\LaravelData\Data;

/**
 * The operator's settings as the token API answers them (#741): the console
 * form without the two switches for the API and the MCP server. A token can
 * neither read nor set them (operator's decision): switching off the API that
 * carries the call, or the MCP server, is a console act.
 */
final class PlatformOperatorSettingsData extends Data
{
    public function __construct(
        public readonly string $name,
        public readonly string $legalName,
        public readonly ?string $contactEmail,
        public readonly ?string $addressLine,
        public readonly ?string $postalCode,
        public readonly ?string $city,
        public readonly string $countryCode,
        public readonly ?string $vatId,
        public readonly ?string $taxNumber,
        public readonly bool $smallBusinessScheme,
        public readonly bool $signupsOpen,
        public readonly DateFormat $dateFormat,
        public readonly TimeFormat $timeFormat,
        public readonly string $locale,
    ) {}

    public static function ofModel(Operator $operator): self
    {
        return new self(
            name: $operator->name,
            legalName: $operator->legal_name,
            contactEmail: $operator->contact_email,
            addressLine: $operator->address_line,
            postalCode: $operator->postal_code,
            city: $operator->city,
            countryCode: $operator->country_code,
            vatId: $operator->vat_id,
            taxNumber: $operator->tax_number,
            smallBusinessScheme: $operator->small_business_scheme,
            signupsOpen: $operator->signups_open,
            dateFormat: DateFormat::tryFrom($operator->date_format) ?? DateFormat::DayMonthYear,
            timeFormat: TimeFormat::tryFrom($operator->time_format) ?? TimeFormat::TwentyFourHour,
            locale: $operator->locale,
        );
    }
}
