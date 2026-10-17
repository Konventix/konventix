<?php

declare(strict_types=1);

namespace Konventix\Messaging\Support;

use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Platform\Operators\OperatorSettings;

/**
 * Where a brand's participants reach a person (#97): the brand's Reply-To
 * from its mail settings, else the operator's contact address. Mail
 * replies and the shop footer both use it, so the address a participant
 * sees is the address that answers.
 */
final readonly class SupportAddress
{
    public function __construct(private OperatorSettings $operators) {}

    public function forBrand(string $brandId): ?string
    {
        $replyTo = BrandMailSettings::withoutBrandScope()->where('brand_id', $brandId)->value('reply_to');

        if (is_string($replyTo) && $replyTo !== '') {
            return $replyTo;
        }

        return $this->operators->contactEmailForBrand($brandId);
    }
}
