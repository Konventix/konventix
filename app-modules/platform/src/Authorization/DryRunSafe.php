<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

/**
 * An Action whose only effects outside the database are `afterCommit`
 * dispatches and the ones `DryRunContext` closes centrally (mail,
 * notifications, queued jobs, files on a disk, outbound HTTP, payment
 * providers), so running it in a rolled-back transaction leaves nothing
 * behind (token API `?dryRun=true`, spec §4.5, #735). An Action that reaches
 * anything else (a process, a raw socket, a client it builds itself) must not
 * carry this marker; `DryRunSafeEffectsTest` scans for the known cases.
 */
interface DryRunSafe {}
