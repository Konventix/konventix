<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Data\OperatorSettingsData;
use Konventix\Platform\Enums\DateFormat;
use Konventix\Platform\Enums\TimeFormat;
use Konventix\Platform\Models\Operator;
use Spatie\LaravelData\Data;

/**
 * The body that replaces the operator's settings through the token API (#741):
 * the console form's fields and rules (one definition, `OperatorSettingsData`),
 * minus `apiEnabled` and `mcpEnabled`. A body that names them is not refused
 * but they are not read: the operator's current values go to the Action, so
 * neither switch moves and no switch event is raised.
 */
final class PlatformOperatorSettingsInput extends Data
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

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return array_diff_key(OperatorSettingsData::rules(), ['apiEnabled' => true, 'mcpEnabled' => true]);
    }

    /** The console's form, with the two switches left where they are. */
    public function toSettings(Operator $operator): OperatorSettingsData
    {
        return new OperatorSettingsData(
            name: $this->name,
            legalName: $this->legalName,
            contactEmail: $this->contactEmail,
            addressLine: $this->addressLine,
            postalCode: $this->postalCode,
            city: $this->city,
            countryCode: $this->countryCode,
            vatId: $this->vatId,
            taxNumber: $this->taxNumber,
            smallBusinessScheme: $this->smallBusinessScheme,
            signupsOpen: $this->signupsOpen,
            dateFormat: $this->dateFormat,
            timeFormat: $this->timeFormat,
            locale: $this->locale,
            apiEnabled: (bool) $operator->api_enabled,
            mcpEnabled: (bool) $operator->mcp_enabled,
        );
    }
}
