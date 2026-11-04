<?php

declare(strict_types=1);

namespace Konventix\Admission\Labels;

/**
 * What one label shows, already narrowed to what the holder enabled (#655,
 * data minimisation): a switched-off or empty field is null. `seat` is the
 * ticket's own wording (`SeatWording`), `seatLine` the same with "Seat" in
 * front when it is a bare place, in the holder's language.
 */
final readonly class BadgeFields
{
    /**
     * @param  list<array{network: string, handle: string}>  $socialHandles
     */
    public function __construct(
        public ?string $username = null,
        public ?string $name = null,
        public ?string $seat = null,
        public ?string $seatLine = null,
        public ?string $ticketType = null,
        public array $socialHandles = [],
        public ?string $qrUrl = null,
    ) {}

    /**
     * @param  array<string, mixed>  $fields  the contract's `fields` object
     */
    public static function fromArray(array $fields): self
    {
        /** @var list<array{network: string, handle: string}> $handles */
        $handles = array_values($fields['social_handles'] ?? []);

        return new self(
            username: $fields['username'] ?? null,
            name: $fields['name'] ?? null,
            seat: $fields['seat'] ?? null,
            seatLine: $fields['seat_line'] ?? (isset($fields['seat']) ? (string) __('Seat :seat', ['seat' => $fields['seat']]) : null),
            ticketType: $fields['ticket_type'] ?? null,
            socialHandles: $handles,
            qrUrl: $fields['qr_url'] ?? null,
        );
    }

    /**
     * The contract's `fields` object: only what is shown (`seat_line` is the
     * renderer's own and stays out of the API).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'username' => $this->username,
            'name' => $this->name,
            'seat' => $this->seat,
            'ticket_type' => $this->ticketType,
            'social_handles' => $this->socialHandles === [] ? null : $this->socialHandles,
            'qr_url' => $this->qrUrl,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * What a test label shows: every field, so the operator sees the layout.
     */
    public static function sample(): self
    {
        return new self(
            username: 'Frag0r',
            name: 'Max Mustermann',
            seat: 'G-12',
            seatLine: (string) __('Seat :seat', ['seat' => 'G-12']),
            ticketType: 'Test',
            socialHandles: [['network' => 'discord', 'handle' => 'frag0r']],
            qrUrl: 'https://konventix.de/u/Frag0r',
        );
    }
}
