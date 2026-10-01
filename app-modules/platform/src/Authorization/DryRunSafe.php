<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

/**
 * An Action whose only effects outside the database are `afterCommit`
 * dispatches, so running it in a rolled-back transaction leaves nothing
 * behind (token API `?dryRun=true`, spec §4.5).
 */
interface DryRunSafe {}
