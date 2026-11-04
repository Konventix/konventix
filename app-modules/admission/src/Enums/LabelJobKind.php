<?php

declare(strict_types=1);

namespace Konventix\Admission\Enums;

/**
 * Why a label job exists (#655): the visitor's first check-in, a console
 * reprint, or the operator's "Print test label" for device bring-up.
 */
enum LabelJobKind: string
{
    case First = 'first';
    case Reprint = 'reprint';
    case Test = 'test';
}
