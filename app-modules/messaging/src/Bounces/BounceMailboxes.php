<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use Illuminate\Contracts\Encryption\DecryptException;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Platform\Brands\BrandSlugs;

/**
 * Which bounce mailbox applies (#562 §5.1, D10). A brand with its own
 * transport uses its own complete bounce configuration or none at all (it
 * sends exactly as before); a brand on the default mailer uses the
 * operator's. The collector reads `all()`: the operator's first, then every
 * brand's, each server account once. Bound `scoped()`.
 */
final class BounceMailboxes
{
    public function __construct(private readonly OperatorBounceMailboxSettings $operator) {}

    public function forSending(?BrandMailSettings $settings): ?BounceMailbox
    {
        if ($settings !== null && self::hasOwnTransport($settings)) {
            return $this->forBrand($settings);
        }

        return $this->operator->mailbox();
    }

    public function forBrand(BrandMailSettings $settings): ?BounceMailbox
    {
        try {
            if (! self::hasOwnTransport($settings)) {
                return null;
            }

            $bounce = $settings->bounce;
        } catch (DecryptException) {
            return null;
        }

        if (! is_array($bounce)) {
            return null;
        }

        $brandId = (string) $settings->brand_id;

        return BounceMailbox::fromConfig($bounce, $brandId, BrandSlugs::of($brandId));
    }

    /**
     * @return list<BounceMailbox>
     */
    public function all(): array
    {
        $mailboxes = [];
        $operator = $this->operator->mailbox();

        if ($operator !== null) {
            $mailboxes[$operator->key] = $operator;
        }

        $brands = BrandMailSettings::withoutBrandScope()
            ->whereNotNull('transport')
            ->whereNotNull('bounce')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($brands as $settings) {
            $mailbox = $this->forBrand($settings);

            if ($mailbox !== null && ! isset($mailboxes[$mailbox->key])) {
                $mailboxes[$mailbox->key] = $mailbox;
            }
        }

        return array_values($mailboxes);
    }

    private static function hasOwnTransport(BrandMailSettings $settings): bool
    {
        $transport = $settings->transport;

        return $transport !== null && $transport !== [];
    }
}
