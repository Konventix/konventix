<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Competition;

use Carbon\CarbonImmutable;
use Konventix\Competition\Enums\CheckInMode;

/**
 * One competition the catalogue phase creates: what the console form would
 * be filled with, plus whether it is published, its prizes and its
 * sponsors. Times are instants; the form's ISO-8601 strings are made from
 * them.
 */
final readonly class ShowcaseCompetitionPlan
{
    /**
     * @param  array<string, mixed>  $settings  the first stage's ruleset
     * @param  list<array{string, string, string|null, string|null}>  $prizes  placement, prize, description, sponsor name
     * @param  list<string>  $sponsors  sponsor names, in order
     */
    public function __construct(
        public string $name,
        public string $slug,
        public string $discipline,
        public string $stageName,
        public string $format,
        public array $settings,
        public CheckInMode $checkInMode,
        public int $maxEntrants,
        public CarbonImmutable $signupOpensAt,
        public CarbonImmutable $signupClosesAt,
        public CarbonImmutable $startsAt,
        public bool $published,
        public string $description,
        public string $rules,
        public array $prizes = [],
        public array $sponsors = [],
    ) {}
}
