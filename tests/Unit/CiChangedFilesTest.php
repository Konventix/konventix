<?php

declare(strict_types=1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| The paths a merge request pipeline's diff touches (#580)
|--------------------------------------------------------------------------
|
| `contrib/ci-changed-files.sh` is the diff `test:php` computes inline since
| #565 — `$CI_MERGE_REQUEST_DIFF_BASE_SHA` against HEAD, the base fetched by sha
| when the shallow clone lacks it — as a script that `verify:format` (and, when
| it is moved over, `test:php`) calls. It answers with the paths on stdout or
| with a non-zero exit and a reason on stderr; the caller then runs the whole
| job. These tests run it against throwaway repositories.
|
*/

$git = function (string $directory, string ...$arguments): string {
    $process = new Process(
        ['git', '-c', 'user.name=CI', '-c', 'user.email=ci@example.test', '-c', 'init.defaultBranch=main', ...$arguments],
        $directory,
    );
    $process->mustRun();

    return trim($process->getOutput());
};

$changedFiles = function (string $directory, ?string $base): Process {
    $process = new Process(
        ['bash', dirname(__DIR__, 2).'/contrib/ci-changed-files.sh'],
        $directory,
        // A pipeline's own variable must not leak in from the runner running this test.
        ['CI_MERGE_REQUEST_DIFF_BASE_SHA' => $base ?? ''],
    );
    $process->run();

    return $process;
};

$withRepository = function (callable $test) use ($git): void {
    $directory = sys_get_temp_dir().'/ci-changed-'.bin2hex(random_bytes(4));
    $filesystem = new Filesystem;
    $filesystem->mkdir($directory);

    try {
        $git($directory, 'init', '--quiet');
        $test($directory, $filesystem);
    } finally {
        $filesystem->remove($directory);
    }
};

$lines = fn (Process $process): array => array_values(array_filter(explode("\n", $process->getOutput()), fn (string $line): bool => $line !== ''));

test('the changed paths are listed between the base sha and HEAD', function () use ($git, $changedFiles, $withRepository, $lines) {
    $withRepository(function (string $directory, Filesystem $filesystem) use ($git, $changedFiles, $lines) {
        $filesystem->dumpFile($directory.'/kept.txt', "kept\n");
        $filesystem->dumpFile($directory.'/edited.php', "one\n");
        $git($directory, 'add', '.');
        $git($directory, 'commit', '--quiet', '-m', 'base');
        $base = $git($directory, 'rev-parse', 'HEAD');

        $filesystem->dumpFile($directory.'/edited.php', "two\n");
        $filesystem->dumpFile($directory.'/app/New.php', "new\n");
        $git($directory, 'add', '.');
        $git($directory, 'commit', '--quiet', '-m', 'first');
        $filesystem->dumpFile($directory.'/resources/js/app.ts', "ts\n");
        $git($directory, 'add', '.');
        $git($directory, 'commit', '--quiet', '-m', 'second');

        $process = $changedFiles($directory, $base);

        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
            ->and($lines($process))->toBe(['app/New.php', 'edited.php', 'resources/js/app.ts']);
    });
});

test('a deleted file and both ends of a rename are listed', function () use ($git, $changedFiles, $withRepository, $lines) {
    $withRepository(function (string $directory, Filesystem $filesystem) use ($git, $changedFiles, $lines) {
        $filesystem->dumpFile($directory.'/gone.php', "gone\n");
        $filesystem->dumpFile($directory.'/old/Name.php', "<?php\n// a moved file, long enough for rename detection to pair it up\n");
        $git($directory, 'add', '.');
        $git($directory, 'commit', '--quiet', '-m', 'base');
        $base = $git($directory, 'rev-parse', 'HEAD');

        $filesystem->remove($directory.'/gone.php');
        $filesystem->mkdir($directory.'/new');
        $git($directory, 'mv', 'old/Name.php', 'new/Name.php');
        $git($directory, 'add', '-A');
        $git($directory, 'commit', '--quiet', '-m', 'move');

        $process = $changedFiles($directory, $base);

        expect($lines($process))->toBe(['gone.php', 'new/Name.php', 'old/Name.php']);
    });
});

test('a UTF-8 file name is printed as it is, not as escapes in quotes', function () use ($git, $changedFiles, $withRepository, $lines) {
    $withRepository(function (string $directory, Filesystem $filesystem) use ($git, $changedFiles, $lines) {
        $filesystem->dumpFile($directory.'/a.txt', "a\n");
        $git($directory, 'add', '.');
        $git($directory, 'commit', '--quiet', '-m', 'base');
        $base = $git($directory, 'rev-parse', 'HEAD');

        $filesystem->dumpFile($directory.'/resources/js/Übersicht.vue', "vue\n");
        $git($directory, 'add', '.');
        $git($directory, 'commit', '--quiet', '-m', 'umlaut');

        $process = $changedFiles($directory, $base);

        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
            ->and($lines($process))->toBe(['resources/js/Übersicht.vue']);
    });
});

test('a path git has to quote is no answer, because the escaped spelling is not the file', function () use ($git, $changedFiles, $withRepository) {
    $withRepository(function (string $directory, Filesystem $filesystem) use ($git, $changedFiles) {
        $filesystem->dumpFile($directory.'/a.txt', "a\n");
        $git($directory, 'add', '.');
        $git($directory, 'commit', '--quiet', '-m', 'base');
        $base = $git($directory, 'rev-parse', 'HEAD');

        $filesystem->dumpFile($directory.'/odd"name.ts', "ts\n");
        $git($directory, 'add', '.');
        $git($directory, 'commit', '--quiet', '-m', 'quoted');

        $process = $changedFiles($directory, $base);

        expect($process->isSuccessful())->toBeFalse()
            ->and($process->getOutput())->toBe('')
            ->and($process->getErrorOutput())->toContain('needs quoting');
    });
});

test('no base sha is no answer', function () use ($git, $changedFiles, $withRepository) {
    $withRepository(function (string $directory, Filesystem $filesystem) use ($git, $changedFiles) {
        $filesystem->dumpFile($directory.'/a.txt', "a\n");
        $git($directory, 'add', '.');
        $git($directory, 'commit', '--quiet', '-m', 'base');

        foreach ([null, ''] as $base) {
            $process = $changedFiles($directory, $base);

            expect($process->isSuccessful())->toBeFalse()
                ->and($process->getOutput())->toBe('')
                ->and($process->getErrorOutput())->toContain('no CI_MERGE_REQUEST_DIFF_BASE_SHA');
        }
    });
});

test('a base the clone does not hold and cannot fetch is no answer', function () use ($git, $changedFiles, $withRepository) {
    $withRepository(function (string $directory, Filesystem $filesystem) use ($git, $changedFiles) {
        $filesystem->dumpFile($directory.'/a.txt', "a\n");
        $git($directory, 'add', '.');
        $git($directory, 'commit', '--quiet', '-m', 'base');
        $git($directory, 'remote', 'add', 'origin', $directory.'/no-such-remote');

        $process = $changedFiles($directory, str_repeat('ab', 20));

        expect($process->isSuccessful())->toBeFalse()
            ->and($process->getOutput())->toBe('')
            ->and($process->getErrorOutput())->toContain('could not be fetched');
    });
});

test('a base the shallow clone lacks is fetched by sha', function () use ($git, $changedFiles, $withRepository, $lines) {
    $withRepository(function (string $origin, Filesystem $filesystem) use ($git, $changedFiles, $lines) {
        // The server side: GitLab serves any reachable sha; a bare file:// remote needs to be told to.
        $git($origin, 'config', 'uploadpack.allowAnySHA1InWant', 'true');
        $filesystem->dumpFile($origin.'/a.txt', "a\n");
        $git($origin, 'add', '.');
        $git($origin, 'commit', '--quiet', '-m', 'base');
        $base = $git($origin, 'rev-parse', 'HEAD');
        $filesystem->dumpFile($origin.'/app/Changed.php', "changed\n");
        $git($origin, 'add', '.');
        $git($origin, 'commit', '--quiet', '-m', 'one');
        $filesystem->dumpFile($origin.'/resources/js/app.ts', "ts\n");
        $git($origin, 'add', '.');
        $git($origin, 'commit', '--quiet', '-m', 'two');

        $clone = $origin.'-clone';
        try {
            $git(dirname($origin), 'clone', '--quiet', '--depth=1', 'file://'.$origin, $clone);
            $missing = new Process(['git', 'cat-file', '-e', $base.'^{commit}'], $clone);
            $missing->run();
            expect($missing->isSuccessful())->toBeFalse('the shallow clone must not hold the base already');

            $process = $changedFiles($clone, $base);

            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
                ->and($lines($process))->toBe(['app/Changed.php', 'resources/js/app.ts']);
        } finally {
            $filesystem->remove($clone);
        }
    });
});
