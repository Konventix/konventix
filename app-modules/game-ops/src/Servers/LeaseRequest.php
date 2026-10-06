<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

/**
 * One lease request. The body is built deterministically (labels sorted, no
 * timestamps), because Spawnpoint answers the same key with a different body
 * with `422 idempotency-key-mismatch`: a retry must be byte-for-byte the
 * request it repeats (spec §6.2, D-GOP-17).
 */
final readonly class LeaseRequest
{
    /**
     * @param  array<string, string>  $labels
     */
    public function __construct(
        public string $idempotencyKey,
        public string $template,
        public int $ttlSeconds,
        public array $labels,
    ) {}

    /**
     * @return array{template: string, ttlSeconds: int, labels: array<string, string>}
     */
    public function body(): array
    {
        $labels = $this->labels;
        ksort($labels);

        return [
            'template' => $this->template,
            'ttlSeconds' => $this->ttlSeconds,
            'labels' => $labels,
        ];
    }
}
