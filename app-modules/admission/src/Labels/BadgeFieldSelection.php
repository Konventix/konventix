<?php

declare(strict_types=1);

namespace Konventix\Admission\Labels;

/**
 * Which fields the holder lets onto the printed label (#655, D-BDG-03). The
 * QR follows the Username switch unless the organiser made it a field of its
 * own (`qrOwn`, #759, D-BDG-21); either way it needs a username.
 *
 * Defaults while the visitor never chose: username, seat and ticket type on;
 * name and social handles off (opt-in). A crew admission always shows its
 * role as the ticket type (D-BDG-09).
 */
final readonly class BadgeFieldSelection
{
    public const array KEYS = ['username', 'name', 'seat', 'ticket_type', 'social_handles'];

    public function __construct(
        public bool $username = true,
        public bool $name = false,
        public bool $seat = true,
        public bool $ticketType = true,
        public bool $socialHandles = false,
        public bool $qr = true,
        public bool $qrOwn = false,
    ) {}

    public static function defaults(): self
    {
        return new self;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    public static function fromArray(array $fields): self
    {
        $defaults = self::defaults();

        return new self(
            username: (bool) ($fields['username'] ?? $defaults->username),
            name: (bool) ($fields['name'] ?? $defaults->name),
            seat: (bool) ($fields['seat'] ?? $defaults->seat),
            ticketType: (bool) ($fields['ticket_type'] ?? $defaults->ticketType),
            socialHandles: (bool) ($fields['social_handles'] ?? $defaults->socialHandles),
            // Absent for a holder who chose before the QR became a field of
            // its own (#759): it then follows the Username switch.
            qr: (bool) ($fields['qr'] ?? $fields['username'] ?? $defaults->qr),
            qrOwn: array_key_exists('qr', $fields),
        );
    }

    public function withTicketTypeForced(): self
    {
        return new self($this->username, $this->name, $this->seat, true, $this->socialHandles, $this->qr, $this->qrOwn);
    }

    /**
     * @return array<string, bool>
     */
    public function toArray(): array
    {
        return [
            'username' => $this->username,
            'name' => $this->name,
            'seat' => $this->seat,
            'ticket_type' => $this->ticketType,
            'social_handles' => $this->socialHandles,
        ] + ($this->qrOwn ? ['qr' => $this->qr] : []);
    }
}
