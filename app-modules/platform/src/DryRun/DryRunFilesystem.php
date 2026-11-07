<?php

declare(strict_types=1);

namespace Konventix\Platform\DryRun;

use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use LogicException;

/**
 * A disk during a dry run (#735): reads pass through to the real disk, every
 * write pretends to have worked and changes nothing. Anything the contract
 * does not name (`temporaryUrl()`, `download()`, ...) is forwarded, so a
 * read-only helper keeps working; the write helpers it does not name are not
 * known to the framework's own Filesystem contract either.
 */
final class DryRunFilesystem implements Cloud
{
    public function __construct(private readonly Filesystem $disk) {}

    /** @param array<int, mixed> $arguments */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->disk->{$method}(...$arguments);
    }

    public function url($path)
    {
        return $this->disk instanceof Cloud ? $this->disk->url($path) : throw new LogicException('This disk has no URL.');
    }

    public function path($path)
    {
        return $this->disk->path($path);
    }

    public function exists($path)
    {
        return $this->disk->exists($path);
    }

    public function get($path)
    {
        return $this->disk->get($path);
    }

    public function readStream($path)
    {
        return $this->disk->readStream($path);
    }

    public function put($path, $contents, $options = [])
    {
        return true;
    }

    /**
     * @param  File|UploadedFile|string|array<string, mixed>|null  $file
     * @param  mixed  $options
     */
    public function putFile($path, $file = null, $options = []): string
    {
        $name = $file instanceof File || $file instanceof UploadedFile ? $file->hashName() : (is_string($file) ? basename($file) : 'dry-run');

        return ltrim(trim((string) (is_string($path) ? $path : ''), '/').'/'.$name, '/');
    }

    /**
     * @param  File|UploadedFile|string|array<string, mixed>|null  $file
     * @param  string|array<string, mixed>|null  $name
     * @param  mixed  $options
     */
    public function putFileAs($path, $file, $name = null, $options = []): string
    {
        return ltrim(trim((string) (is_string($path) ? $path : ''), '/').'/'.(is_string($name) ? $name : 'dry-run'), '/');
    }

    /** @param  array<string, mixed>  $options */
    public function writeStream($path, $resource, array $options = [])
    {
        return true;
    }

    public function getVisibility($path)
    {
        return $this->disk->getVisibility($path);
    }

    public function setVisibility($path, $visibility)
    {
        return true;
    }

    public function prepend($path, $data)
    {
        return true;
    }

    public function append($path, $data)
    {
        return true;
    }

    /** @param  string|array<int, string>  $paths */
    public function delete($paths)
    {
        return true;
    }

    public function copy($from, $to)
    {
        return true;
    }

    public function move($from, $to)
    {
        return true;
    }

    public function size($path)
    {
        return $this->disk->size($path);
    }

    public function lastModified($path)
    {
        return $this->disk->lastModified($path);
    }

    public function files($directory = null, $recursive = false)
    {
        return $this->disk->files($directory, $recursive);
    }

    public function allFiles($directory = null)
    {
        return $this->disk->allFiles($directory);
    }

    public function directories($directory = null, $recursive = false)
    {
        return $this->disk->directories($directory, $recursive);
    }

    public function allDirectories($directory = null)
    {
        return $this->disk->allDirectories($directory);
    }

    public function makeDirectory($path)
    {
        return true;
    }

    public function deleteDirectory($directory)
    {
        return true;
    }
}
