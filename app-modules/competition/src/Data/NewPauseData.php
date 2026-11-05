<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\PauseKind;
use Spatie\LaravelData\Data;

/**
 * A new board pause over the token API (#666): `PauseData` plus the event it
 * belongs to. The console names the event in a separate field beside the form;
 * a token API call has one body, and its schema (which MCP tools take their
 * arguments from) has to name the event too.
 */
final class NewPauseData extends Data
{
    public function __construct(
        public readonly string $eventId,
        public readonly string $label,
        public readonly string $startsAt,
        public readonly string $endsAt,
        public readonly PauseKind $kind,
        public readonly ?float $slowFactor = null,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return ['eventId' => ['required', 'ulid'], ...PauseData::rules()];
    }

    public function pause(): PauseData
    {
        return new PauseData($this->label, $this->startsAt, $this->endsAt, $this->kind, $this->slowFactor);
    }
}
