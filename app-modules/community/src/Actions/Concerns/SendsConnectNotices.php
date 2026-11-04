<?php

declare(strict_types=1);

namespace Konventix\Community\Actions\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Community\Data\ConnectNoticeData;
use Konventix\Community\Models\CommunityProfile;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Models\Brand;
use Throwable;

/**
 * The in-app notices of Connect (#655, ADR-0041/0048: the module that owns
 * the event owns its message). Sent after the commit; a failed send is a
 * warning and never undoes the request or the answer. Topics and templates
 * are registered in `CommunityServiceProvider`.
 */
trait SendsConnectNotices
{
    private function notifyConnect(string $recipientId, string $aboutUserId, string $brandId, string $templateKey, string $topicKey): void
    {
        DB::afterCommit(function () use ($recipientId, $aboutUserId, $brandId, $templateKey, $topicKey): void {
            try {
                $brand = Brand::query()->findOrFail($brandId);
                $base = app(BrandUrl::class)->baseFor($brand);
                $username = (string) CommunityProfile::query()->whereKey($aboutUserId)->value('username');

                app(SendMessage::class)->handle(new SendMessageRequest(
                    recipientId: $recipientId,
                    templateKey: $templateKey,
                    payload: new ConnectNoticeData(
                        brandName: $brand->name,
                        brandUrl: $base ?? '',
                        url: ($base ?? '').route('community.contacts.index', [], false),
                        handle: '@'.$username,
                    ),
                    brandId: $brandId,
                    topicKey: $topicKey,
                ));
            } catch (Throwable $failure) {
                report($failure);
                Log::warning('A connection notice could not be sent.', [
                    'recipient_id' => $recipientId,
                    'brand_id' => $brandId,
                    'template' => $templateKey,
                    'failure' => $failure::class,
                ]);
            }
        });
    }
}
