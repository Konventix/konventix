<?php

declare(strict_types=1);

namespace Konventix\Staffing\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\CrewTeamMembership;
use Konventix\Staffing\Models\Team;

/**
 * @extends Factory<CrewTeamMembership>
 */
class CrewTeamMembershipFactory extends Factory
{
    /** @var class-string<CrewTeamMembership> */
    protected $model = CrewTeamMembership::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'crew_member_id' => CrewMember::factory(),
            'team_id' => Team::factory(),
            'function' => null,
            'from_shift' => false,
        ];
    }
}
