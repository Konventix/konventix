<?php

declare(strict_types=1);

namespace Konventix\Admission\Labels;

/**
 * What the organiser leaves to the visitor on the label (#759, D-BDG-20): each
 * field is `always` on, `choice` (the visitor decides, with a default) or
 * `never`. Fields: username, name, seat, ticket type, social handles and the
 * profile QR.
 *
 * `legacy()` is today's behaviour and what applies until a brand saves its
 * own table: every field a choice, defaults as in D-BDG-03, and the QR
 * following the Username switch (`qrOwn` false). Once a table is saved the QR
 * is a field of its own (D-BDG-21).
 */
final readonly class BadgeFieldConfig
{
    public const string ALWAYS = 'always';

    public const string CHOICE = 'choice';

    public const string NEVER = 'never';

    public const array MODES = [self::ALWAYS, self::CHOICE, self::NEVER];

    public const array KEYS = ['username', 'name', 'seat', 'ticket_type', 'social_handles', 'qr'];

    /**
     * @param  array<string, array{mode: string, default: bool}>  $fields
     */
    public function __construct(public array $fields, public bool $qrOwn) {}

    public static function legacy(): self
    {
        return new self(self::defaults(), false);
    }

    /**
     * The form's starting point: today's defaults (D-BDG-03), QR a choice, on.
     *
     * @return array<string, array{mode: string, default: bool}>
     */
    public static function defaults(): array
    {
        $on = ['mode' => self::CHOICE, 'default' => true];
        $off = ['mode' => self::CHOICE, 'default' => false];

        return ['username' => $on, 'name' => $off, 'seat' => $on, 'ticket_type' => $on, 'social_handles' => $off, 'qr' => $on];
    }

    /**
     * A stored table; anything missing or unknown falls back to the default.
     *
     * @param  array<string, mixed>  $stored
     */
    public static function fromArray(array $stored): self
    {
        $fields = self::defaults();

        foreach (self::KEYS as $key) {
            $entry = $stored[$key] ?? null;

            if (is_array($entry) && in_array($entry['mode'] ?? null, self::MODES, true)) {
                $fields[$key] = ['mode' => $entry['mode'], 'default' => (bool) ($entry['default'] ?? $fields[$key]['default'])];
            }
        }

        return new self($fields, true);
    }

    /**
     * A holder's choices clamped to the rules: `never` is off, `always` on.
     */
    public function constrain(BadgeFieldSelection $chosen): BadgeFieldSelection
    {
        $values = $chosen->toArray();
        $out = [];

        foreach (self::KEYS as $key) {
            $mode = $this->fields[$key]['mode'];
            $out[$key] = match ($mode) {
                self::ALWAYS => true,
                self::NEVER => false,
                default => (bool) ($values[$key] ?? $this->fields[$key]['default']),
            };
        }

        return new BadgeFieldSelection(
            username: $out['username'],
            name: $out['name'],
            seat: $out['seat'],
            ticketType: $out['ticket_type'],
            socialHandles: $out['social_handles'],
            qr: $this->qrOwn ? $out['qr'] : $out['username'],
            qrOwn: $this->qrOwn,
        );
    }

    /**
     * What a visitor who never chose gets: each field's default, clamped.
     */
    public function initial(): BadgeFieldSelection
    {
        $values = array_map(static fn (array $field): bool => $field['default'], $this->fields);

        return $this->constrain(BadgeFieldSelection::fromArray($values));
    }
}
