#!/usr/bin/env bash
#
# What does a merge request owe pint and prettier? Changed paths in (stdin, one
# per line, `contrib/ci-changed-files.sh`); out (stdout) either the single line
# `full`, or the line `selected` followed by one `php <path>` / `prettier <path>`
# line per file to check, sorted and unique. The first line is always one of the
# two, so an answer that is cut short cannot read as "nothing to check".
# `verify:format` asks this on a merge request whose target is not
# main (#580) and runs the whole check everywhere else without asking.
# tests/Unit/CiFormatSelectionTest.php pins it.
#
# Both formatters judge a file by itself, so a file the merge request did not
# change is as clean as develop left it. That stops being true when the rules
# change, hence `full` when a path
#
#   configures a formatter   pint.json, composer.json/composer.lock (which
#                            pint's version comes from), .prettierrc*,
#                            prettier.config.*, .prettierignore, .editorconfig
#                            (prettier reads it), package.json and
#                            package-lock.json (prettier and its plugins),
#                            wherever in the tree they sit
#   feeds a plugin           resources/css/app.css is prettier-plugin-
#                            tailwindcss's stylesheet (`tailwindStylesheet`):
#                            its theme decides the class order of every Vue file
#   no paths at all          an empty diff is a diff nobody computed
#
# and nothing else is special: `.gitlab-ci.yml` and these scripts do not change
# what either tool says about any file. The selected files are only the
# changed ones that can matter; the tools decide the rest.
#
#   php        every changed `*.php`. pint skips what its configuration
#              excludes (storage/, vendor/, blade views, …) when it is run
#              through contrib/ci-pint-config.sh, so that list is not copied
#              here.
#   prettier   what `npm run format:check` covers: anything under resources/
#              and the module frontends' ts/tsx/vue/js/css/json. Which of those
#              prettier handles, and which .prettierignore leaves alone, is
#              `prettier --ignore-unknown`'s call. tests/Unit pins the scope
#              to package.json's `format:check`.
#
# Deleted files are listed like any other; the caller drops what no longer
# exists. Why it chose goes to stderr, in the words the job log should carry.
# A non-zero exit means no answer: the caller runs the full check.
set -eu

full() {
    printf 'format selection: full check (%s)\n' "$1" >&2
    echo full
    exit 0
}

out=
saw_path=
# `|| [ -n "$path" ]`: a last line without its newline is still a path, and
# dropping it would be the one way to skip a file by accident.
while IFS= read -r path || [ -n "$path" ]; do
    [ -n "$path" ] || continue
    saw_path=yes
    case "$path" in
        pint.json|*/pint.json|composer.json|composer.lock|package.json|package-lock.json \
        |.prettierrc|.prettierrc.*|*/.prettierrc|*/.prettierrc.* \
        |prettier.config.*|*/prettier.config.* \
        |.prettierignore|*/.prettierignore \
        |.editorconfig|*/.editorconfig)
            full "$path configures the formatters" ;;
        resources/css/app.css)
            full "$path is the stylesheet prettier-plugin-tailwindcss orders classes by" ;;
    esac
    case "$path" in
        *.php) out="${out}php ${path}"$'\n' ;;
    esac
    if [[ "$path" == resources/* ]] \
        || [[ "$path" =~ ^app-modules/[^/]+/resources/.+\.(ts|tsx|vue|js|css|json)$ ]]; then
        out="${out}prettier ${path}"$'\n'
    fi
done

[ -n "$saw_path" ] || full "no changed paths"

out=$(printf '%s' "$out" | LC_ALL=C sort -u)
php_count=$(printf '%s\n' "$out" | grep -c '^php ' || true)
prettier_count=$(printf '%s\n' "$out" | grep -c '^prettier ' || true)
printf 'format selection: pint %s file(s), prettier %s file(s)\n' "$php_count" "$prettier_count" >&2
echo selected
[ -z "$out" ] || printf '%s\n' "$out"
