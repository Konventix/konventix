<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;

/**
 * What a check-in desk asks (D-RES-04, F3c): the tickets (`admissions[]`) and
 * the people (`users[]`) whose places it wants. Bounded, because a desk asks
 * about one guest or one team, and ULIDs only: nothing else can be an id here.
 * Both may be left out; asking for nothing answers nothing.
 */
final class SeatLocationRequestData extends Data
{
    public const int MAX_SUBJECTS = 40;

    /**
     * @param  list<string>  $admissions
     * @param  list<string>  $users
     */
    public function __construct(
        public readonly array $admissions = [],
        public readonly array $users = [],
    ) {}

    /**
     * Written in full: the nested `*.*` keys have no property to hang an
     * attribute on (`ShapeData::rules()` says why).
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [
            'admissions' => ['array', 'max:'.self::MAX_SUBJECTS],
            'admissions.*' => ['string', 'ulid'],
            'users' => ['array', 'max:'.self::MAX_SUBJECTS],
            'users.*' => ['string', 'ulid'],
        ];
    }
}
