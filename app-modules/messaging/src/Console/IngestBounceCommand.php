<?php

declare(strict_types=1);

namespace Konventix\Messaging\Console;

use Illuminate\Console\Command;
use Konventix\Messaging\Bounces\BounceEffectFailed;
use Konventix\Messaging\Bounces\BounceProcessor;

/**
 * `messaging:ingest-bounce {path}` (#562 amendment 3): one bounce file (an
 * `.eml` saved from a mail client or the mailbox) through the same pipeline
 * as the collector, without IMAP. For staging verification — dev and staging
 * send through Mailpit, which returns nothing — and for support. Records with
 * `mailbox = manual`; prints the outcome only (never an address): a failed
 * recording names the exception class, never its message, which can carry
 * the address in its SQL bindings. Oversized, unreadable and failed exit
 * non-zero.
 */
final class IngestBounceCommand extends Command
{
    protected $signature = 'messaging:ingest-bounce {path : An RFC 5322 file (.eml) holding one bounce}';

    protected $description = 'Run one bounce file through the bounce pipeline (classify, attribute, record, suppress) without IMAP';

    public function handle(BounceProcessor $processor): int
    {
        $path = (string) $this->argument('path');

        if (! is_file($path) || ! is_readable($path)) {
            $this->error('The file cannot be read.');

            return self::FAILURE;
        }

        if ((int) filesize($path) > (int) config('messaging.bounces.max_bytes')) {
            $this->line('Outcome: oversized');

            return self::FAILURE;
        }

        $raw = @file_get_contents($path);

        if ($raw === false) {
            $this->error('The file cannot be read.');

            return self::FAILURE;
        }

        try {
            $result = $processor->process($raw, 'manual');
        } catch (BounceEffectFailed $failure) {
            $this->error('Outcome: effect failed ('.class_basename($failure->getPrevious() ?? $failure).')');

            return self::FAILURE;
        }

        $this->line('Outcome: '.$result->outcome->value.($result->kind === null || $result->kind->value === $result->outcome->value ? '' : ' ('.$result->kind->value.')'));

        return self::SUCCESS;
    }
}
