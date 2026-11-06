<?php

declare(strict_types=1);

namespace Konventix\Platform\DryRun;

use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemManager;

/**
 * The `Storage` facade's root during a dry run (#735): every disk it hands
 * out, configured or built from a config array, is a `DryRunFilesystem` over
 * the real one. Resolved lazily, so a disk that is not configured on this
 * instance is never built.
 */
final class DryRunDisks implements Factory
{
    public function __construct(private readonly FilesystemManager $disks) {}

    public function disk($name = null): Filesystem
    {
        return new DryRunFilesystem($this->disks->disk($name));
    }

    public function drive(?string $name = null): Filesystem
    {
        return $this->disk($name);
    }

    public function cloud(?string $name = null): Filesystem
    {
        return $this->disk($name ?? (string) config('filesystems.cloud'));
    }

    /** @param  array<string, mixed>  $config */
    public function build(string|array $config): Filesystem
    {
        return new DryRunFilesystem($this->disks->build($config));
    }

    /** @param  array<int, mixed>  $arguments */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->disk()->{$method}(...$arguments);
    }
}
