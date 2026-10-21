<?php

declare(strict_types=1);

use App\Support\PublicStorageLink;

/*
| The public storage link is created once, whoever races for it (#591):
| parallel test workers seed against one shared `public/` directory.
*/

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir().'/public-storage-link-'.bin2hex(random_bytes(6));
    mkdir($this->dir.'/target', 0777, true);
    $this->link = $this->dir.'/storage';
});

afterEach(function (): void {
    if (is_link($this->link)) {
        unlink($this->link);
    }
    @rmdir($this->dir.'/target');
    @rmdir($this->dir);
});

test('creates the link when nothing is there', function (): void {
    PublicStorageLink::ensure($this->link, fn (): bool => symlink($this->dir.'/target', $this->link));

    expect(is_link($this->link))->toBeTrue();
});

test('leaves an existing or dangling link alone', function (string $target): void {
    symlink($this->dir.'/'.$target, $this->link);
    $called = false;

    PublicStorageLink::ensure($this->link, function () use (&$called): void {
        $called = true;
    });

    expect($called)->toBeFalse();
})->with(['existing' => 'target', 'dangling' => 'not-created-yet']);

test('a caller that loses the race to another one does not fail', function (): void {
    PublicStorageLink::ensure($this->link, function (): void {
        // The winner links first; the loser's symlink() then reports it.
        symlink($this->dir.'/target', $this->link);

        throw new ErrorException('symlink(): File exists');
    });

    expect(is_link($this->link))->toBeTrue();
});

test('a failure that leaves no link behind is not swallowed', function (): void {
    PublicStorageLink::ensure($this->link, function (): void {
        throw new ErrorException('symlink(): Permission denied');
    });
})->throws(ErrorException::class, 'Permission denied');
