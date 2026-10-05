<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Konventix\GameOps\Rules\ConnectionBaseUrl;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The connection form, both kinds (design §4.2). `SaveConnection` keeps only
 * the fields of the kind being saved (`ConnectionKind::secretKeys()`), and a
 * blank write-only secret keeps the stored one: the browser never had it to
 * send back. Every other field overwrites, so it can be cleared, and
 * `clearWebhookHmac` is the explicit way to drop the webhook secret (an
 * instance that is not Spawnpoint's webhook target leaves it empty, §8.4).
 */
#[TypeScript]
final class ConnectionInput extends Data
{
    public function __construct(
        public readonly string $baseUrl,
        public readonly ?string $tokenUrl = null,
        public readonly ?string $clientId = null,
        public readonly ?string $username = null,
        public readonly ?string $password = null,
        public readonly ?string $webhookHmac = null,
        public readonly ?string $token = null,
        public readonly ?string $webhookBaseUrl = null,
        public readonly bool $clearWebhookHmac = false,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'baseUrl' => ['required', 'string', 'max:2048', new ConnectionBaseUrl],
            'tokenUrl' => ['nullable', 'string', 'max:2048', new ConnectionBaseUrl],
            'webhookBaseUrl' => ['nullable', 'string', 'max:2048', new ConnectionBaseUrl],
            'clientId' => ['nullable', 'string', 'max:255'],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:1024'],
            'webhookHmac' => ['nullable', 'string', 'max:1024'],
            'token' => ['nullable', 'string', 'max:1024'],
            'clearWebhookHmac' => ['boolean'],
        ];
    }
}
