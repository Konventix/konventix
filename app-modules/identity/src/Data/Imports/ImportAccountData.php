<?php

declare(strict_types=1);

namespace Konventix\Identity\Data\Imports;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Attributes\Validation\Email;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Data;

final class ImportAccountData extends Data
{
    /**
     * @param  array{providerUserId: string, nickname?: ?string, avatarUrl?: ?string, linkedAt?: ?string}|null  $steam
     * @param  list<string>  $roles
     */
    public function __construct(
        #[Max(191)] public readonly string $reference,
        #[Max(64)] public readonly string $username,
        #[Max(255)] public readonly string $name,
        #[Email] public readonly ?string $email,
        #[Regex('/^\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{53}$/')] public readonly ?string $passwordHash,
        public readonly CarbonImmutable $createdAt,
        public readonly ?CarbonImmutable $firstSeenAt = null,
        public readonly ?array $steam = null,
        public readonly array $roles = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'steam' => ['nullable', 'array'],
            'steam.providerUserId' => ['required_with:steam', 'string', 'max:64'],
            'steam.nickname' => ['nullable', 'string', 'max:255'],
            'steam.avatarUrl' => ['nullable', 'string', 'max:2048'],
            'steam.linkedAt' => ['nullable', 'date'],
            'roles' => ['array'],
            'roles.*' => ['string', 'max:191'],
        ];
    }
}
