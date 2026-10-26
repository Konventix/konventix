<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

use Konventix\Identity\Models\User;

/**
 * The personas after {@see ShowcasePeopleSeeder::personas()}: their
 * accounts, which of them this run created, and the password it generated
 * (null when it generated none) with the personas it belongs to.
 */
final readonly class PersonaOutcome
{
    /**
     * @param  array<string, User>  $accounts  keyed by `Persona::value`
     * @param  list<Persona>  $created
     * @param  list<Persona>  $passwordPersonas
     */
    public function __construct(
        public array $accounts,
        public array $created,
        public ?string $password,
        public array $passwordPersonas,
    ) {}
}
