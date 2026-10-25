<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

use Konventix\Identity\Enums\ProfileVisibility;

/**
 * The seven log-in personas of the showcase brand (STORY.md "Personas",
 * D-DEMO-04). They share one generated password, printed once by the run
 * that created them; `--reset-persona-password` issues a new one.
 *
 * What each is for, and so which slice gives them what:
 *
 * - `Anna`: attendee. Paid seat ticket at Live (checked in, seat picked) and
 *   at Vorverkauf; public profile, named on the seat plan; filed a support
 *   request.
 * - `Ben`: clan captain. Bought the "10er Reihe" row ticket at Vorverkauf,
 *   named the row group, assigned some holders, has open holder invites.
 * - `Clara`: helper (role Helper). Shifts at Live (one now), at Vorverkauf
 *   (claimed), one given back.
 * - `David`: player. Team captain in the running CS2 bracket at Live (a
 *   match waiting for his result report), pre-signed for CS2 at Vorverkauf.
 * - `Emil`: buyer. An order at Vorverkauf waiting for a bank transfer, one
 *   overdue and dunned.
 * - `Frieda`: fresh account. No tickets, private profile; for trying a
 *   purchase with a Stripe test card.
 * - `Hanna`: entrance staff (role Entrance Staff). Sees only what the door
 *   needs.
 *
 * The foundation creates the accounts, their memberships, their profile
 * switches (below, saved through Identity's `UpdateOwnProfile`) and their
 * roles; everything else in the list is a slice's.
 */
enum Persona: string
{
    case Anna = 'anna';
    case Ben = 'ben';
    case Clara = 'clara';
    case David = 'david';
    case Emil = 'emil';
    case Frieda = 'frieda';
    case Hanna = 'hanna';

    /** Every showcase address ends in this domain (`.invalid`, RFC 2606: never deliverable). */
    public const string EMAIL_DOMAIN = 'demo.konventix.invalid';

    public function displayName(): string
    {
        return ucfirst($this->value).' Demo';
    }

    public function email(): string
    {
        return $this->value.'@'.self::EMAIL_DOMAIN;
    }

    public function username(): string
    {
        return 'demo-'.$this->value;
    }

    /**
     * The brand role the persona holds on the demo brand (a module default,
     * ADR-0045), or null for none.
     */
    public function roleName(): ?string
    {
        return match ($this) {
            self::Clara => 'Helper',
            self::Hanna => 'Entrance Staff',
            default => null,
        };
    }

    /** One English line for the console summary. */
    public function purpose(): string
    {
        return match ($this) {
            self::Anna => 'attendee: seat tickets at Live and Vorverkauf, a support request',
            self::Ben => 'clan captain: the 10er Reihe row ticket at Vorverkauf',
            self::Clara => 'helper: shifts at Live and Vorverkauf',
            self::David => 'player: CS2 team captain at Live, pre-signed at Vorverkauf',
            self::Emil => 'buyer: bank-transfer orders at Vorverkauf, one dunned',
            self::Frieda => 'fresh account: try a purchase with a Stripe test card',
            self::Hanna => 'entrance staff: the door view',
        };
    }

    public function profileVisibility(): ProfileVisibility
    {
        return match ($this) {
            self::Anna, self::Ben, self::Clara, self::David => ProfileVisibility::Public,
            self::Frieda => ProfileVisibility::Event,
            self::Emil, self::Hanna => ProfileVisibility::Internal,
        };
    }

    /** Listed on attendee lists and in the crew section (ADR-0064). */
    public function listedInAttendees(): bool
    {
        return in_array($this, [self::Anna, self::Ben, self::Clara, self::David], true);
    }

    /** Named on a public seat plan of an event that allows it (ADR-0089). */
    public function showsSeatPublicly(): bool
    {
        return in_array($this, [self::Anna, self::Ben, self::David], true);
    }

    public function tagline(): ?string
    {
        return match ($this) {
            self::Anna => 'Seit Jahren auf jeder Demo-LAN dabei',
            self::Ben => 'Captain von Clan Demo',
            self::Clara => 'Hilft am Infopoint',
            self::David => 'CS2, am liebsten als Entry',
            default => null,
        };
    }
}
