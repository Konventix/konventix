<?php

declare(strict_types=1);

namespace Konventix\GameOps\Sessions;

use RuntimeException;

/**
 * The session or its server changed while a job was talking to TMT2 (the
 * desk abandoned, attached a manual server, a lease expired). The job undoes
 * what it just created instead of going live (Review Focus 3).
 */
final class SessionMovedOn extends RuntimeException {}
