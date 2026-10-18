<?php

declare(strict_types=1);

namespace Konventix\Admission\Doors;

use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\RegistrationSummary;

/**
 * What the door's verdict calls a ticket (entrance PWA design §5.6): its
 * registration type's name as Admission knows it, else the admission's role
 * (a crew ticket has no registration).
 */
final class TicketTypeLabel
{
    public function of(Admission $admission): string
    {
        $typeName = $admission->registration_id === null ? null : RegistrationSummary::withoutBrandScope()
            ->where('brand_id', $admission->brand_id)
            ->where('registration_id', $admission->registration_id)
            ->value('type_name');

        return is_string($typeName) && $typeName !== '' ? $typeName : $admission->role;
    }
}
