<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

/**
 * Who may use a coupon (spec D-CPN-06): a person Platform's `EventAudience`
 * counts for the event (confirmed registration, ticket, accepted shift), or
 * one checked in at it (`Platform\Audience\EventAttendance`, answered by
 * Admission). Several rows mean "any of these"; none means everyone.
 */
enum CouponAudienceRule: string
{
    case EventAudience = 'event_audience';
    case EventAttended = 'event_attended';
}
