<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

/**
 * A `MovesMoney` Action that charges the acting token's money limit itself,
 * through `Konventix\Platform\Money\MoneyLimit::reserve()`, at the one place
 * the amount is known and before anything moves (#743).
 *
 * The marker is the Action's promise; the dispatcher lets a token through on
 * it. Never add it to an Action that merely wraps another one: the check has
 * to sit in the code that reaches the provider, not in a controller.
 */
interface ChecksMoneyLimit extends MovesMoney {}
