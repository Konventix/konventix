<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * "Verbindung testen" (#562 A6, §10.4): the folder's message count, or the
 * one failure sentence — whatever went wrong, so a console admin cannot tell
 * "nothing listens there" from "it answered".
 */
#[TypeScript]
final class BounceMailboxTestData extends Data
{
    public function __construct(
        public readonly bool $ok,
        public readonly string $message,
    ) {}

    public static function succeeded(string $folder, int $count): self
    {
        return new self(true, __('Connected: folder ":folder" holds :count messages.', ['folder' => $folder, 'count' => (string) $count]));
    }

    public static function failed(): self
    {
        return new self(false, __('The connection test failed. Check server, port, encryption, credentials and folder.'));
    }
}
