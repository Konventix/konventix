#!/usr/bin/env bash
#
# phpunit.xml with its test suites replaced by one suite holding the given
# directories or test files (stdout). `php artisan test --parallel` takes a
# single path — paratest answers a second one with "Too many arguments,
# expected arguments "path"" — so the several directories
# contrib/ci-test-selection.sh selects (#565), and the files one shard of
# `test:php` runs (contrib/ci-test-shard.php, #582), reach the parallel runner
# as a configuration file instead. An argument ending in `.php` becomes a
# `<file>`, anything else a `<directory>`; files keep the order given, which
# is the order paratest hands them to its workers. Everything else in
# phpunit.xml (the environment overrides, the source filter, the excluded
# groups) is copied untouched.
#
#   contrib/ci-test-config.sh tests/Unit app-modules/commerce/tests > phpunit.selection.xml
#   php artisan test --parallel --configuration=phpunit.selection.xml
#
# Exits non-zero, and prints nothing useful, when phpunit.xml has no
# <testsuites> block to replace: a configuration without a suite would run no
# tests and pass, which is the one way this could skip a test silently.
set -eu
cd "$(dirname "$0")/.."

[ "$#" -gt 0 ] || { echo "usage: $0 <test directory or file>..." >&2; exit 2; }

awk -v dirs="$*" '
    /<testsuites>/ {
        seen = 1
        print
        print "        <testsuite name=\"Selection\">"
        n = split(dirs, list, " ")
        for (i = 1; i <= n; i++) {
            tag = list[i] ~ /\.php$/ ? "file" : "directory"
            print "            <" tag ">" list[i] "</" tag ">"
        }
        print "        </testsuite>"
        skip = 1
        next
    }
    /<\/testsuites>/ { skip = 0 }
    !skip { print }
    END { if (!seen) exit 1 }
' phpunit.xml
