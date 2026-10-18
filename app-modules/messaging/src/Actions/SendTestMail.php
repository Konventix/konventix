<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Konventix\Messaging\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Data\TestMailData;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Sending\ResolveBrandTimezone;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\OperatorDateTimeFormat;

/**
 * "Send test mail to me" (Task 8, ADR-0048 decisions 4/6): an operator
 * confirming a brand's sender identity and the branded layout actually
 * render, addressed to their own account email — never a domain event, and
 * never logged as anything other than what it is (`messaging.test-mail`).
 */
final class SendTestMail implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageSenderIdentity;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function __construct(
        private readonly SendMessage $sendMessage,
        private readonly OperatorDateTimeFormat $dates,
        private readonly ResolveBrandTimezone $brandTimezone,
    ) {}

    public function handle(Brand $brand, string $toEmail): void
    {
        $this->sendMessage->handle(new SendMessageRequest(
            recipientId: null,
            templateKey: 'messaging.test-mail',
            payload: new TestMailData(
                brandName: $brand->name,
                date: $this->dates->date(now(), $this->brandTimezone->handle($brand->getKey())),
            ),
            recipientEmail: $toEmail,
            // The operator reads the test mail in the language they are
            // using the console in (ADR-0068 §5).
            recipientLocale: app()->getLocale(),
            brandId: $brand->getKey(),
        ));
    }
}
