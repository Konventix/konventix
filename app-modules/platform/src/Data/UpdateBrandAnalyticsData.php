<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Analytics\AnalyticsSettings;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The brand's Plausible site (#90, D-ANA-01): the tracker's script id as the
 * dashboard issues it (`pa-…`), or empty to switch analytics off for the
 * brand.
 */
#[TypeScript]
final class UpdateBrandAnalyticsData extends Data
{
    public function __construct(
        public readonly ?string $scriptId = null,
    ) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'scriptId' => ['nullable', 'string', 'max:64', 'regex:'.AnalyticsSettings::SCRIPT_ID_PATTERN],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'scriptId.regex' => __('The script id looks like pa-… and is the file name of the tracker the Plausible dashboard issues.'),
        ];
    }
}
