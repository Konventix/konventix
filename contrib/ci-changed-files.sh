#!/usr/bin/env bash
#
# The paths a merge request pipeline's diff touches: `git diff` from
# $CI_MERGE_REQUEST_DIFF_BASE_SHA (the diff base GitLab names for the merge
# request) to HEAD, one path per line on stdout. `verify:format` asks it
# (#580) to check only what the merge request changed; it is the same diff
# `test:php` has computed inline since #565, as a script any job can call.
# tests/Unit/CiChangedFilesTest.php pins it.
#
# Run it from the repository root. A non-zero exit means "no answer" and the
# message on stderr says why: the caller must then do the full job, never
# skip it. That covers a pipeline without a base sha (a push, not a merge
# request), a base the clone does not hold and a one-commit fetch by sha
# cannot get, and a path git had to quote (it prints those with escapes, and a
# selection that took the escaped spelling for a different file would skip the
# file).
#
# `--no-renames`: with rename detection a moved file lists only its new path,
# and whatever depended on the old one would never hear of it. Deleted files
# are listed too; a caller that needs the files themselves filters them out.
#
# The shallow clone usually holds the base already. When it does not, fetching
# that single commit by sha is cheaper than `GIT_DEPTH: "0"`, and a two-tree
# diff needs no history in between.
set -eu

base="${CI_MERGE_REQUEST_DIFF_BASE_SHA:-}"
if [ -z "$base" ]; then
    echo "changed files: no CI_MERGE_REQUEST_DIFF_BASE_SHA, so no merge request diff" >&2
    exit 1
fi

if ! git cat-file -e "$base^{commit}" 2>/dev/null; then
    if ! git fetch --quiet --no-tags --depth=1 origin "$base"; then
        echo "changed files: base $base is not in the clone and could not be fetched" >&2
        exit 1
    fi
fi

# core.quotePath=false: a UTF-8 file name is printed as it is, not as octal
# escapes in double quotes.
changed=$(git -c core.quotePath=false diff --name-only --no-renames "$base" HEAD)

if printf '%s\n' "$changed" | grep -q '^"'; then
    echo "changed files: a changed path needs quoting, so the list cannot be trusted" >&2
    exit 1
fi

printf '%s\n' "$changed"
