<?php

declare(strict_types=1);

namespace Konventix\Content\Actions;

use BackedEnum;
use Konventix\Content\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Content\Enums\Permission;
use Konventix\Content\Models\ContentEntry;
use Konventix\Messaging\Actions\SendAnnouncementTestMail;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * An announcement's test send (#354): up to ten real mails to the addresses
 * the editor listed, sent at once and never publishing anything. Messaging
 * owns the send (its Action, called from here — Messaging is converted in a
 * later release); Content owns who may ask for it, which is why this write is
 * an Action of its own and not a call from the controller. The type guard
 * ("only an announcement") and the per-account address budget are the
 * controller's, before the dispatch: they are about the request, not the
 * entry.
 */
final class SendEntryTestMail implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public function __construct(private readonly SendAnnouncementTestMail $send) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageEntries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    /**
     * @param  list<string>  $addresses
     * @return int the number of mails Messaging accepted (zero: every address was refused)
     */
    public function handle(ContentEntry $entry, array $addresses): int
    {
        return $this->send->handle(
            $entry->brand_id,
            (string) $entry->getKey(),
            $entry->slug,
            $entry->title,
            $entry->mailBody(),
            $addresses,
        );
    }
}
