<?php

declare(strict_types=1);

namespace Konventix\Community\Actions\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Community\Data\ProfileModerationNoticeData;
use Konventix\Community\Profiles\ProfileFields;
use Konventix\Messaging\Actions\SendMessage;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Models\Brand;
use Throwable;

/**
 * Tells a profile's owner in-app (topic `community.profile-moderated`) that a
 * moderator acted on their profile. Sent after the commit; a failed send is a
 * warning and never undoes the moderation (Support's notices work the same
 * way). Reporters get no feedback — they are not told here either.
 */
trait NotifiesProfileOwner
{
    /**
     * @param  list<string>  $fields  ProfileFields keys; empty for a block
     */
    private function notifyOwner(string $userId, string $brandId, string $templateKey, array $fields, ?string $reason): void
    {
        DB::afterCommit(function () use ($userId, $brandId, $templateKey, $fields, $reason): void {
            try {
                $brand = Brand::query()->findOrFail($brandId);
                $base = app(BrandUrl::class)->baseFor($brand);

                app(SendMessage::class)->handle(new SendMessageRequest(
                    recipientId: $userId,
                    templateKey: $templateKey,
                    payload: new ProfileModerationNoticeData(
                        brandName: $brand->name,
                        brandUrl: $base ?? '',
                        url: ($base ?? '').route('profile.edit', [], false),
                        reasonLineDe: $this->reasonLine($reason, 'de'),
                        reasonLineEn: $this->reasonLine($reason, 'en'),
                        fieldsDe: ProfileFields::joined($fields, 'de'),
                        fieldsEn: ProfileFields::joined($fields, 'en'),
                    ),
                    brandId: $brandId,
                    topicKey: 'community.profile-moderated',
                ));
            } catch (Throwable $failure) {
                report($failure);
                Log::warning('A profile moderation notice could not be sent.', [
                    'user_id' => $userId,
                    'brand_id' => $brandId,
                    'template' => $templateKey,
                    'failure' => $failure::class,
                ]);
            }
        });
    }

    private function reasonLine(?string $reason, string $locale): string
    {
        return $reason === null || $reason === '' ? '' : __('Reason: :reason', ['reason' => $reason], $locale);
    }
}
