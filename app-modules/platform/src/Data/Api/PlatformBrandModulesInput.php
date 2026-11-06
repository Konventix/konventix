<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Modules\ModuleGate;
use Spatie\LaravelData\Data;

/**
 * The modules to switch for a brand (#741): module name to on or off. Only the
 * named modules change. Unlike the console, which ignores a name it does not
 * know, a name that is not a switchable module is a validation error, so a
 * typo cannot read as success.
 */
final class PlatformBrandModulesInput extends Data
{
    /** @param  array<string, bool>  $modules */
    public function __construct(
        public readonly array $modules,
    ) {}

    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'modules' => ['required', 'array', 'min:1', function (string $attribute, mixed $value, \Closure $fail): void {
                $unknown = array_diff(array_map('strval', array_keys((array) $value)), app(ModuleGate::class)->gateableModuleNames());

                if ($unknown !== []) {
                    $fail(__('Not a module that can be switched: :modules', ['modules' => implode(', ', $unknown)]));
                }
            }],
            'modules.*' => ['boolean'],
        ];
    }
}
