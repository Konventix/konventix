#!/usr/bin/env bash
#
# pint.json narrowed to the given files (stdout): pint then checks exactly
# those, and only those its own configuration would check anyway. Paths in
# (stdin, one per line); `verify:format` pipes the `php` lines of
# contrib/ci-format-selection.sh through it on a merge request (#580).
# tests/Unit/CiFormatSelectionTest.php pins it.
#
#   printf '%s\n' app/Foo.php | contrib/ci-pint-config.sh > /tmp/pint.json
#   vendor/bin/pint --test --config=/tmp/pint.json
#
# Why not `pint --test app/Foo.php`: pint takes explicit paths literally and
# skips its configuration's finder. Handed `storage/app/x.php`, a blade view or
# `frankenphp-worker.php` it checks them, although `pint.json` and its own
# defaults (blade views, _ide_helper*, dot files, bootstrap/cache, build,
# node_modules, storage, vendor) leave them out of the whole-repository run -
# so the selection would fail on files the full run accepts. The finder options
# pint.json may carry are exclude, in, notPath and notName (Symfony Finder's
# methods of those names; anything else is ignored, which is what `path` did
# when this was first tried), so the narrowing is a `notPath`: one pattern that
# matches every path except the given ones,
#
#     #^(?!(?:app/Foo\.php|app/Bar\.php)$)#
#
# added to whatever notPath pint.json already has. Every exclusion, now or after
# a pint upgrade, stays pint's to decide, and the walk over the tree is
# the only cost beyond the files themselves.
#
# One pattern has a limit: PCRE refuses to compile one past roughly 64 KB
# ("regular expression is too large"), measured at 33 KB of paths (500 files)
# fine and 53 KB (800) not, and pint dies on that rather than checking less. The
# list is therefore capped at 16000 bytes of paths, some 270 files.
#
# Exits non-zero, printing nothing useful, when there is no path (an empty
# alternative would exclude everything, so nothing would be checked and the job
# would pass), when the paths do not fit, or when pint.json cannot be read. The
# caller then runs the full check.
set -eu
cd "$(dirname "$0")/.."

php -r '
    $config = json_decode(file_get_contents("pint.json"), true, 512, JSON_THROW_ON_ERROR);
    if (! is_array($config)) {
        fwrite(STDERR, "pint.json is not an object\n");
        exit(1);
    }
    $paths = array_values(array_filter(
        explode("\n", stream_get_contents(STDIN)),
        fn (string $path): bool => $path !== "",
    ));
    if ($paths === []) {
        fwrite(STDERR, "usage: paths on stdin, one per line\n");
        exit(2);
    }
    $alternatives = implode("|", array_map(fn (string $path): string => preg_quote($path, "#"), $paths));
    if (strlen($alternatives) > 16000) {
        fwrite(STDERR, count($paths)." paths do not fit one pattern\n");
        exit(3);
    }
    $config["notPath"] = [...(array) ($config["notPath"] ?? []), "#^(?!(?:".$alternatives.")$)#"];
    echo json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
'
