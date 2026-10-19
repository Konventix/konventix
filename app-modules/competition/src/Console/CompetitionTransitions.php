<?php

declare(strict_types=1);

namespace Konventix\Competition\Console;

use Konventix\Competition\Enums\CompetitionStatus;

/**
 * The lifecycle's buttons on the console (design §4): every arrow out of a
 * state, the list's one forward arrow, and their labels in the reader's
 * locale (ADR-0068; the English is the catalog key).
 */
final class CompetitionTransitions
{
    /**
     * @return list<array{status: string, label: string}>
     */
    public static function options(CompetitionStatus $status): array
    {
        return array_map(
            fn (CompetitionStatus $target): array => [
                'status' => $target->value,
                'label' => self::label($status, $target),
            ],
            $status->allowedTransitions(),
        );
    }

    /**
     * The forward arrow only: what the list offers as one button.
     *
     * @return array{0: CompetitionStatus|null, 1: string|null}
     */
    public static function next(CompetitionStatus $status): array
    {
        $next = match ($status) {
            CompetitionStatus::Draft => CompetitionStatus::Published,
            CompetitionStatus::Published => CompetitionStatus::SignupClosed,
            CompetitionStatus::SignupClosed => CompetitionStatus::Running,
            CompetitionStatus::Running => CompetitionStatus::Finished,
            CompetitionStatus::Finished, CompetitionStatus::Cancelled => null,
        };

        return [$next, $next === null ? null : self::label($status, $next)];
    }

    public static function label(CompetitionStatus $from, CompetitionStatus $to): string
    {
        return match (true) {
            $to === CompetitionStatus::Published && $from === CompetitionStatus::SignupClosed => __('Reopen signup'),
            $to === CompetitionStatus::Published => __('Publish'),
            $to === CompetitionStatus::Draft => __('Unpublish'),
            $to === CompetitionStatus::SignupClosed => __('Close signup'),
            $to === CompetitionStatus::Running => __('Start'),
            $to === CompetitionStatus::Finished => __('Finish'),
            // Not "Cancel", which reads as "close this form" beside a save
            // button (final review, part 3, I2).
            $to === CompetitionStatus::Cancelled => __('Cancel competition'),
        };
    }
}
