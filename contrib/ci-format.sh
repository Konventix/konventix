#!/usr/bin/env bash
#
# The checks `verify:format` makes, in the form the pipeline runs them (#580):
# pint, then prettier. In the review pipeline of a merge request into develop
# they cover only what the merge request changed; everywhere else, and whenever
# the selection cannot be made, they cover the whole repository exactly as
# `composer lint:check` and `npm run format:check` do. A selection that could
# not be made is never a skipped check.
#
# "The review pipeline" is the contract of #583: a job does less only when
# `PIPELINE_ROLE` is exactly `review` and `REVIEW_PIPELINE_DEPTH` is not `full`.
# The merge train (any other role, whatever its event type: this script never
# looks at `merge_train`), develop, main and a merge request into main run the
# whole check, because they are the verdict on the tree that lands. A merge
# request into main stays whole in its review too: a release diff is most of
# the repository, so a selection would save little (and pint's pattern limit
# sends it to the full pint anyway), and the release is where a skipped file
# costs most.
#
#   bash contrib/ci-format.sh            what the job runs; needs vendor/ and node_modules/
#   bash contrib/ci-format.sh --decide   log the decision and print `decision full`
#                                        or `decision selected`; run no formatter
#
# Reproduce a review's run locally (the diff base is a commit the clone holds):
#
#   CI_PIPELINE_SOURCE=merge_request_event PIPELINE_ROLE=review \
#   CI_MERGE_REQUEST_TARGET_BRANCH_NAME=develop \
#   CI_MERGE_REQUEST_DIFF_BASE_SHA=$(git merge-base origin/develop HEAD) bash contrib/ci-format.sh
#
# Which files the merge request owes is contrib/ci-changed-files.sh (the diff)
# and contrib/ci-format-selection.sh (the decision); contrib/ci-pint-config.sh
# turns the PHP files into a pint configuration that keeps pint's own
# exclusions. Every branch logs a `format selection:` line saying what ran and why.
set -eu
cd "$(dirname "$0")/.."

# What `composer lint:check` does, so a change to that script stays the one place
# that says how pint is run.
full_pint() {
    composer lint:check
}

# What `npm run format:check` does, with prettier's cache. The cache is keyed by
# the file's content (a fresh checkout stamps every file with a new mtime, which
# the default strategy reads as a change) and lives in .cache/prettier, a
# directory the job's `cache:` keeps. Prettier hashes its own options and version
# into the cache, but not the stylesheet prettier-plugin-tailwindcss orders
# classes by, and not .editorconfig's effect through its own file: the name of
# the cache file is therefore a hash of everything that configures the run, so a
# changed rule starts from an empty cache and the old file is deleted. A
# cached entry is only ever "this content passed with these rules".
full_prettier() {
    local key
    mkdir -p .cache/prettier
    key=$(cat .prettierrc* .prettierignore .editorconfig package-lock.json resources/css/app.css 2>/dev/null \
        | sha256sum | cut -c1-16)
    find .cache/prettier -type f ! -name "$key" -delete
    npm run format:check -- --cache --cache-strategy content --cache-location=".cache/prettier/$key"
}

# The files of a plan that still exist (a deleted file has nothing to check),
# for one tool: `existing php`, `existing prettier`.
existing() {
    local path
    printf '%s\n' "$plan" | sed -n "s/^$1 //p" | while IFS= read -r path; do
        if [ -f "$path" ]; then printf '%s\n' "$path"; fi
    done
}

plan=full
if [ "${CI_PIPELINE_SOURCE:-}" != merge_request_event ]; then
    echo "format selection: full check (a push, not a merge request)"
elif [ "${PIPELINE_ROLE:-}" != review ]; then
    echo "format selection: full check (pipeline role ${PIPELINE_ROLE:-unset}: only the review is bounded, the merge train runs the whole bar)"
elif [ "${REVIEW_PIPELINE_DEPTH:-light}" = full ]; then
    echo "format selection: full check (REVIEW_PIPELINE_DEPTH is full, the review is the train)"
elif [ "${CI_MERGE_REQUEST_TARGET_BRANCH_NAME:-}" = main ]; then
    echo "format selection: full check (merge request into main)"
else
    echo "format selection: review of a merge request, diff against ${CI_MERGE_REQUEST_DIFF_BASE_SHA:-<no base sha>}"
    if changed=$(bash contrib/ci-changed-files.sh); then
        # The reason for a `full` is on stderr, already in the log.
        plan=$(printf '%s\n' "$changed" | bash contrib/ci-format-selection.sh) || plan=full
    else
        echo "format selection: full check (the merge request diff could not be computed)"
    fi
    # Only a first line of `selected` is a selection; anything else is not an answer.
    if [ "$(printf '%s\n' "$plan" | sed -n 1p)" != selected ]; then
        plan=full
    fi
fi

if [ "${1:-}" = --decide ]; then
    echo "decision $(printf '%s\n' "$plan" | sed -n 1p)"
    exit 0
fi

if [ "$plan" = full ]; then
    full_pint
    full_prettier
    exit 0
fi

php_files=$(existing php)
if [ -z "$php_files" ]; then
    echo "format selection: pint has no file to check"
else
    config=$(mktemp)
    trap 'rm -f "$config"' EXIT
    if printf '%s\n' "$php_files" | bash contrib/ci-pint-config.sh > "$config"; then
        vendor/bin/pint --parallel --test --config="$config"
    else
        echo "format selection: full pint (the selection could not be turned into a configuration)"
        full_pint
    fi
fi

prettier_files=$(existing prettier)
if [ -z "$prettier_files" ]; then
    echo "format selection: prettier has no file to check"
else
    # --ignore-unknown: the selection is everything changed under the paths
    # `npm run format:check` covers; what prettier has no parser for, and what
    # .prettierignore leaves out, it skips, as the whole-directory run does.
    printf '%s\n' "$prettier_files" | xargs -d '\n' node_modules/.bin/prettier --check --ignore-unknown
fi
