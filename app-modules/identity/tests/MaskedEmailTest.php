<?php

declare(strict_types=1);

use Konventix\Identity\Profile\MaskedEmail;

it('masks the local part and keeps the domain', function (string $address, string $masked): void {
    expect(MaskedEmail::of($address))->toBe($masked);
})->with([
    'long local part' => ['jonas.meier@hochschule.example', 'jo***@hochschule.example'],
    'three characters' => ['old@fh.example', 'ol***@fh.example'],
    'two characters' => ['jo@fh.example', 'j***@fh.example'],
    'one character' => ['j@fh.example', '***@fh.example'],
    'no at sign' => ['nonsense', '***'],
]);
