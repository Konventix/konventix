<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Actions\SetEntranceDeviceLock;
use Konventix\Admission\Doors\DeviceLockHash;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the Devices tab posts for a door's PIN lock (#657): a new PIN (empty
 * keeps the current one), whether to remove it, and the idle time in minutes
 * (0 = never locks by itself). The PIN is 4 to 8 digits; it never comes back
 * in a response.
 */
#[TypeScript]
final class SetDeviceLockData extends Data
{
    public function __construct(
        public readonly ?string $pin = null,
        public readonly bool $removePin = false,
        public readonly int $idleMinutes = SetEntranceDeviceLock::DEFAULT_IDLE_MINUTES,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'pin' => ['nullable', 'string', 'regex:/^[0-9]{'.DeviceLockHash::MIN_DIGITS.','.DeviceLockHash::MAX_DIGITS.'}$/'],
            'removePin' => ['boolean'],
            'idleMinutes' => ['required', 'integer', 'in:'.implode(',', SetEntranceDeviceLock::IDLE_MINUTES)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'pin.regex' => __('The PIN must be :min to :max digits.', ['min' => DeviceLockHash::MIN_DIGITS, 'max' => DeviceLockHash::MAX_DIGITS]),
        ];
    }
}
