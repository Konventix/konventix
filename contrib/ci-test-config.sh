#!/usr/bin/env bash
#
# phpunit.xml with its test suites replaced by one suite holding the given
# directories (stdout). `php artisan test --parallel` takes a single path —
# paratest answers a second one with "Too many arguments, expected arguments
# "path"" — so the several directories contrib/ci-test-selection.sh selects
# (#565) reach the parallel runner as a configuration file instead. Everything
# else in phpunit.xml (the environment overrides, the source filter, the
# excluded groups) is copied untouched.
#
#   contrib/ci-test-config.sh tests/Unit app-modules/commerce/tests > phpunit.selection.xml
#   php artisan test --parallel --configuration=phpunit.selection.xml
#
# Exits non-zero, and prints nothing useful, when phpunit.xml has no
# <testsuites> block to replace: a configuration without a suite would run no
# tests and pass, which is the one way this could skip a test silently.
set -eu
cd "$(dirname "$0")/.."

[ "$#" -gt 0 ] || { echo "usage: $0 <test directory>..." >&2; exit 2; }

awk -v dirs="$*" '
    /<testsuites>/ {
        seen = 1
        print
        print "        <testsuite name=\"Selection\">"
        n = split(dirs, list, " ")
        for (i = 1; i <= n; i++) print "            <directory>" list[i] "</directory>"
        print "        </testsuite>"
        skip = 1
        next
    }
    /<\/testsuites>/ { skip = 0 }
    !skip { print }
    END { if (!seen) exit 1 }
' phpunit.xml
