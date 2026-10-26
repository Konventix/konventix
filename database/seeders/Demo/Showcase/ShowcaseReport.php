<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

use Konventix\Event\Models\Event;
use Konventix\Platform\Models\Brand;

/**
 * What a showcase run did, for the command's summary.
 */
final readonly class ShowcaseReport
{
    /**
     * @param  list<Event>  $events  every showcase event of the brand, oldest first
     * @param  list<string>  $createdEventSlugs  the events this run created and seeded
     * @param  list<string>  $concludedEventSlugs  live editions this run concluded
     * @param  list<Persona>  $createdPersonas
     * @param  string|null  $personaPassword  set when this run created personas or reset their password
     * @param  list<Persona>  $passwordPersonas  the personas `$personaPassword` belongs to
     */
    public function __construct(
        public Brand $brand,
        public string $url,
        public bool $brandCreated,
        public array $events,
        public array $createdEventSlugs,
        public array $concludedEventSlugs,
        public array $createdPersonas,
        public ?string $personaPassword,
        public array $passwordPersonas,
        public int $createdMembers,
    ) {}

    /** Whether the run found everything in place and seeded nothing. */
    public function nothingToDo(): bool
    {
        return ! $this->brandCreated
            && $this->createdEventSlugs === []
            && $this->concludedEventSlugs === []
            && $this->createdPersonas === []
            && $this->personaPassword === null
            && $this->createdMembers === 0;
    }
}
