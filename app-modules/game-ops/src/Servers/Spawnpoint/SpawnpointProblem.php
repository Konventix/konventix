<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers\Spawnpoint;

use Illuminate\Http\Client\Response;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ProviderRejected;
use Konventix\GameOps\Servers\ProviderUnavailable;
use RuntimeException;

/**
 * An `application/problem+json` answer from Spawnpoint (guide §9), reduced
 * to what may be said out loud: status, problem name, and the title of a
 * Spawnpoint problem type (fixed per type by Spawnpoint). `detail` and
 * `invalidParams` are never read, because they echo the request, and a
 * generic `about:blank` title is dropped because a proxy could have
 * written it.
 *
 * The mapping follows the guide's "Do" column:
 * - **Retry later** (`ProviderUnavailable`): 5xx, `lease-releasing` (after
 *   five seconds), `lease-not-ready`, `continue-expired`.
 * - **Configuration** (`ProviderMisconfigured`): 401/403, unknown
 *   template, a TTL above the template's maximum, a game mismatch.
 * - **Bug** (`ProviderRejected`): everything else.
 */
final readonly class SpawnpointProblem
{
    private const string PREFIX = 'https://spawnpoint.sxcs.de/problems/';

    private const array RETRYABLE = ['lease-releasing', 'lease-not-ready', 'continue-expired'];

    private const array CONFIGURATION = ['insufficient-scope', 'unknown-template', 'ttl-exceeds-max', 'game-mismatch'];

    public function __construct(
        public int $status,
        public string $type,
        public string $title,
        public ?int $retryAfterSeconds,
    ) {}

    public static function of(Response $response): self
    {
        $json = $response->json();
        $type = is_array($json) && is_string($json['type'] ?? null) ? $json['type'] : 'about:blank';
        $title = is_array($json) && is_string($json['title'] ?? null) && self::nameOf($type) !== 'about:blank'
            ? self::cleanTitle($json['title'])
            : '';
        $retryAfter = $response->header('Retry-After');

        return new self(
            status: $response->status(),
            type: $type,
            title: $title,
            retryAfterSeconds: is_numeric($retryAfter) ? max(0, (int) $retryAfter) : null,
        );
    }

    /** The problem's short name (`lease-releasing`), or `about:blank`. */
    public function name(): string
    {
        return self::nameOf($this->type);
    }

    /**
     * The name under Spawnpoint's prefix, only when it is a plain slug
     * (`^[a-z0-9-]{1,64}$`): anything else (a path, a query, control
     * characters) is treated as `about:blank`, because the name ends up in
     * an exception message.
     */
    private static function nameOf(string $type): string
    {
        if (! str_starts_with($type, self::PREFIX)) {
            return 'about:blank';
        }

        $name = substr($type, strlen(self::PREFIX));

        return preg_match('/^[a-z0-9-]{1,64}$/D', $name) === 1 ? $name : 'about:blank';
    }

    /** Control and format characters (newlines included) and runs of whitespace become one space; the title is capped at 120 characters. */
    private static function cleanTitle(string $title): string
    {
        $clean = preg_replace('/[\p{C}\s]+/u', ' ', $title);

        return trim(mb_substr(is_string($clean) ? $clean : '', 0, 120));
    }

    public function exception(string $operation): RuntimeException
    {
        $name = $this->name();
        $message = sprintf(
            'Spawnpoint %s failed: %d %s%s',
            $operation,
            $this->status,
            $name,
            $this->title === '' ? '' : " ({$this->title})",
        );

        if ($this->status >= 500 || $this->status === 429 || in_array($name, self::RETRYABLE, true)) {
            $exception = new ProviderUnavailable($message);
            $exception->retryAfterSeconds = $this->retryAfterSeconds ?? ($name === 'lease-releasing' ? 5 : null);

            return $exception;
        }

        if ($this->status === 401 || $this->status === 403 || in_array($name, self::CONFIGURATION, true)) {
            return new ProviderMisconfigured($message);
        }

        return new ProviderRejected($message);
    }
}
