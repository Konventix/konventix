#!/usr/bin/env bash
#
# Which Pest directories does a merge request pipeline owe? Changed paths in
# (stdin, one per line); out (stdout) either the single line `full` or the
# test directories to run, sorted and unique. `test:php` asks this on a merge
# request into develop (#565) and runs the whole suite everywhere else without
# asking. tests/Unit/CiTestSelectionTest.php pins it.
#
# The mapping is contrib/verify-plan.sh's, run once per changed path. That is
# on purpose: a path no rule of the plan covers comes back as empty output, and
# that is how this script finds it without carrying a second copy of the case
# table that could drift from the first. The rules on top of the plan:
#
#   `full` from the plan   config, routes, database, the lockfile, the test
#                          bootstrap, the platform module — every test reads
#                          them, so every test runs
#   a path the plan does not cover and that is not documentation
#   (bootstrap/, Dockerfile, .gitlab-ci.yml, package.json, frankenphp/ …)
#                          nobody has said which tests it reaches, so all of
#                          them run. An unmapped path never skips a test.
#   documentation          docs/, .ai/, *.md and LICENSE — the same list the
#                          docs/ branch guard (`docs:only`) holds — selects
#                          nothing by itself, a module's SPEC.md included;
#                          except docs/operations.md and docs/api/, which
#                          tests read, so they cost the full suite
#   no paths at all        `full`: an empty diff is a diff nobody computed
#
# Anything else: the plan's directories that exist, plus tests/Unit — the
# architecture test guards the module boundaries, and a selection that skipped
# it would let a cross-module import through. The `js` marker is dropped:
# vitest is `test:js`'s job. What a selection cannot see is a change in one
# module that breaks another's tests; develop runs everything and catches it
# there.
#
# Why it chose goes to stderr, in the words the job log should carry. A
# non-zero exit means no answer: the caller runs the full suite.
set -eu
cd "$(dirname "$0")/.."

full() {
    printf 'test selection: full suite (%s)\n' "$1" >&2
    echo full
    exit 0
}

mapped_dirs=
saw_path=
# `|| [ -n "$path" ]`: a last line without its newline is still a path, and
# dropping it would be the one way to skip a test by accident.
while IFS= read -r path || [ -n "$path" ]; do
    [ -n "$path" ] || continue
    saw_path=yes
    case "$path" in
        # Documentation the suite reads: the observability coverage test and
        # the programme rollout walk docs/operations.md, the contract test
        # reads the OpenAPI document. Rare enough to pay the whole suite.
        docs/operations.md|docs/api/*) full "$path is read by tests" ;;
        # Ahead of the plan, not after it: a module's SPEC.md or TODO.md is
        # documentation too, and the plan would map platform's to `full`.
        docs/*|.ai/*|*.md|LICENSE) continue ;;
        # Paths the plan answers with "everything" or not at all, although the
        # tests that read them are known: the root catalogues are read by
        # tests/Unit's catalogue test and the locale and error-page tests in
        # tests/Feature, .env.example by HealthAndBackupTest. Platform's Vue
        # and catalogue reach Pest only through the SSR shell and dry-run
        # tests in tests/Feature and platform's own page tests — not through
        # every module's suite, which is what the plan's `full` for platform
        # is about (its PHP). #578.
        lang/*|.env.example)
            mapped_dirs="${mapped_dirs}tests/Feature"$'\n'
            continue
            ;;
        app-modules/platform/resources/js/*|app-modules/platform/lang/*)
            mapped_dirs="${mapped_dirs}app-modules/platform/tests"$'\n'"tests/Feature"$'\n'
            continue
            ;;
    esac
    plan=$(printf '%s\n' "$path" | bash contrib/verify-plan.sh)
    if [ -z "$plan" ]; then
        full "$path is not covered by contrib/verify-plan.sh"
    fi
    if printf '%s\n' "$plan" | grep -qx full; then
        full "$path reaches every test"
    fi
    mapped_dirs="$mapped_dirs$plan"$'\n'
    case "$path" in
        # tests/Feature/DryRunTest.php renders every console screen from the
        # route table against the demo seed: a module's new route or a change
        # to its demo seeders can break it without touching anything the
        # module's own tests read (F5a's product-category screen did, on
        # develop, 2026-10-21). The module's own list of what the dry run
        # skips (`tests/dry-run.php`) is read by that test alone.
        app-modules/*/routes/*|app-modules/*/database/seeders/*|app-modules/*/tests/dry-run.php)
            mapped_dirs="${mapped_dirs}tests/Feature"$'\n'
            ;;
    esac
done

[ -n "$saw_path" ] || full "no changed paths"

dirs=tests/Unit
while IFS= read -r line; do
    case "$line" in
        ''|js) ;;
        *)
            # A module the merge request deletes still has a mapping and no
            # directory left to run.
            if [ -d "$line" ]; then dirs="$dirs"$'\n'"$line"; fi
            ;;
    esac
done <<< "$mapped_dirs"

dirs=$(printf '%s\n' "$dirs" | LC_ALL=C sort -u)
printf 'test selection: %s\n' "$(printf '%s\n' "$dirs" | paste -sd' ' -)" >&2
printf '%s\n' "$dirs"
