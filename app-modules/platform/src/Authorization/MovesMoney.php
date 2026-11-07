<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

/**
 * Marks an Action that moves money out, attests that money moved, or changes
 * what an existing order owes (D-TOK-MONEY, #743).
 *
 * **An API token is refused such an Action by default.** `ActionDispatcher`
 * denies (and audits as `authorization.denied`) a token that dispatches a
 * `MovesMoney` Action, unless the Action also implements `ChecksMoneyLimit`
 * and so applies the per-token limit itself. A person in the console and the
 * system are not affected. A new money Action therefore fails closed: marking
 * it is the cheap part, and `MoneyActionsAreMarkedTest` fails when a Commerce
 * Action under a money capability is not marked.
 */
interface MovesMoney {}
