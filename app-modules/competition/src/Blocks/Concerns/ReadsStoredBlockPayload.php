<?php

declare(strict_types=1);

namespace Konventix\Competition\Blocks\Concerns;

/**
 * Reads a Competition block's stored payload the way every page-builder block
 * must: an odd stored shape — a number where a string belongs, a key that
 * was never written — is normalised, never thrown on, because a hand-edited
 * row must not take a public page down. Validation is the save path's job
 * (the payload Data classes); this is the render path's tolerance.
 */
trait ReadsStoredBlockPayload
{
    /**
     * @param  array<string, mixed>  $data
     */
    private function stringOf(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? trim($data[$key]) : '';
    }

    /**
     * An editor's optional text: blank is "none".
     *
     * @param  array<string, mixed>  $data
     */
    private function optionalTextOf(array $data, string $key): ?string
    {
        $value = $this->stringOf($data, $key);

        return $value === '' ? null : $value;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function flagOf(array $data, string $key, bool $default): bool
    {
        return is_bool($data[$key] ?? null) ? $data[$key] : $default;
    }
}
