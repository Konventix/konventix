<?php

declare(strict_types=1);

namespace Konventix\Platform\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * An artisan command an API call ran exited non-zero: 500 with a machine
 * code and the tail of the command's output. The `problemCode` property is
 * what Extensibility's `ProblemRenderer` reads by name.
 */
final class CommandFailedException extends HttpException
{
    private const int TAIL = 500;

    public readonly string $problemCode;

    private function __construct(string $code, string $message)
    {
        parent::__construct(500, $message);
        $this->problemCode = $code;
    }

    public static function backfill(string $name, int $exitCode, string $output): self
    {
        return new self('backfill_failed', self::message("The backfill {$name} failed (exit {$exitCode})", $output));
    }

    public static function roleSync(int $exitCode, string $output): self
    {
        return new self('role_sync_failed', self::message("permissions:sync failed (exit {$exitCode})", $output));
    }

    private static function message(string $head, string $output): string
    {
        $output = trim($output);

        return $output === '' ? $head.'.' : $head.': '.mb_substr($output, -self::TAIL);
    }
}
