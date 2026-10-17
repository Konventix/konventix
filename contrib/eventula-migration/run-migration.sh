#!/usr/bin/env bash
# Eventula -> Konventix ueber die Token-API, mit hartem Stopp nach jeder Pruefzeile.
#
#   export KONVENTIX_API_URL=https://api.<operator-host>      # mit oder ohne /v1
#   export KONVENTIX_API_TOKEN=kvx_...                        # nie in die Shell-History schreiben
#   run-migration.sh --dry-run  <dump.sql>                    # erst trocken
#   run-migration.sh --work "$WORK" <dump.sql>                # dann echt
#
# Runbook: docs/runbook-eventula-migration.md, Abschnitt "Lauf ueber die API".
# Shell-Regel (zsh-Falle aus dem Staging-Lauf): Befehle sind Funktionen oder
# Arrays, nie ein mehrwortiger Text in einer Variablen.

set -euo pipefail

HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)

# --- Sollwerte (aus dem Runbook; stimmt eine nicht, ist der Schritt nicht fertig) ---------------
# Die Vorgaben gelten fuer den Dump 2026-09-22-001.sql. Ein neuerer Dump bringt seine Werte mit
# --expect FILE (Zeilen EXPECT_NAME=Wert, von einem Menschen gegen die Auszuege abgenommen).

EXPECT_TABLES=59 EXPECT_DUMP_USERS=932
EXPECT_USERS_LINE='253 Konten, 143 mit Steam, 14 ohne E-Mail, 17 Brand-Admins'
EXPECT_EVENTS_LINE='6 Events, 64 Ticketarten, 1 davon zur Unterscheidung umbenannt, 4 ausgelassen, 7 Crew/Freiticket angelegt, 1 Ort(e)'
EXPECT_SALES_LINE='449 Bestellungen mit 454 Tickets, 32 Tickets ohne Bestellung; ausgelassen: 1 Abendkasse unbezahlt, 60 widerrufen'
EXPECT_SALES_EVENTS_LINE='je Event: 2=104, 3=53, 4=110, 6=114, 7=81, 9=24'
EXPECT_ACCOUNTS=253 EXPECT_STEAM=143 EXPECT_PLACEHOLDERS=14 EXPECT_ADMINS=17 EXPECT_WITH_PASSWORD=158
EXPECT_EVENTS=6 EXPECT_CONCLUDED=5 EXPECT_PUBLISHED=1 EXPECT_TYPES=64 EXPECT_TYPES_WITHOUT_GRANT=6
EXPECT_REGISTRATIONS=486 EXPECT_PAID=454 EXPECT_NONE=32 EXPECT_ORDERS=449 EXPECT_GROSS='13167.30'
EXPECT_ADMISSIONS=426 EXPECT_UNPLACED=24 EXPECT_QUOTA_CONSUMED=24 EXPECT_BUYERS=201
EXPECT_HELP_LINE='2 Kategorien, 25 Einträge, 5 Bilder' EXPECT_HELP_CATEGORIES=2 EXPECT_HELP_ENTRIES=25 EXPECT_HELP_IMAGES=5
readonly SEAT_QUOTA='Sitzplätze'

readonly VENUE_SLUG_EXPECTED='mensa-hochschule-stralsund'
readonly CONTAINER=${EVENTULA_CONTAINER:-eventula-mig}
readonly MYSQL_PORT=13306
readonly BRAND_PATH='brands/{brand}'
readonly TEXT_SLUGS=(registration-terms terms privacy imprint withdrawal)
readonly GATE_ISSUE=380

# --- Optionen ------------------------------------------------------------------------------------

DRY=0
FROM=1
TO=11
WORK=${WORK:-}
DUMP=
TEXTS_DIR=
HELP_DIR=
HELP_REVIEWED=0
EXTRACT_HELP=0
CONVERT_HELP=0
TEXTS_REVIEWED=0
TEXTS_VERSION=1.0
TEXTS_EFFECTIVE_AT=
POLICY_SCOPE=brand
GATE_FIXED=0
SETUP_FILE=
SETUP_EVENTS=sx31
SETUP_PLANS=()
SKIP_SETUP=0
KEEP_MYSQL=0
CONVERT_TEXTS=0
PYTHON=${PYTHON:-python3}
CLEANUP_DONE=0
BASELINE_FILE=
ACCEPT_NO_BASELINE=0
EXPECT_FILE=

usage() {
    cat <<'EOF'
Usage: run-migration.sh [options] <dump.sql>

  --dry-run                 every call that supports it runs with dryRun=true, nothing persists;
                            routes without dry-run support are skipped ("skipped in dry run")
  --from N / --to N         first and last step (default 1 and 11; step 12 is opt-in); a rerun after a stop goes with --from
  --step help               the help pages (FAQ), step 12 (= --from 12 --to 12)
  --extract-help            extract the help pages from the throwaway MySQL into <work>/help, then stop
  --convert-help            convert <id>.html in the help dir with pandoc, print review flags, then stop
  --help-dir DIR            help pages as <id>.md plus images/ (default: <work>/help)
  --help-reviewed           a person has read the converted help pages (step 12 refuses without it)
  --work DIR                work directory (extracts, payloads, state); reuse it for reruns
  --texts-dir DIR           legal texts as <slug>.md (default: <work>/texts)
  --texts-reviewed          a person has read the converted texts (step 7 refuses without it)
  --convert-texts           convert <slug>.html in the texts dir with pandoc, then stop
  --texts-version LABEL     version label of the legal texts (default 1.0)
  --texts-effective-at TS   effective date of the texts (default: end of the account import)
  --policy-scope brand|operator   where the policies live (default brand; operator needs an operator-level token)
  --consent-gate-fixed      #380 is closed; otherwise the wrapper asks `glab issue view 380`
  --setup-file FILE         use this exported event setup instead of exporting from staging
  --setup-events LIST       event slugs for the export (default sx31)
  --setup-plan EVENT=ULID   seat plan to export from the source (repeatable)
  --skip-setup              leave the event setup to the console (runbook 2.5)
  --keep-mysql              do not remove the throwaway MySQL at the end
  --baseline-file FILE      the import summary taken before the first write (when this work directory has none)
  --accept-no-baseline      no baseline exists: compare brand-wide figures absolutely (only on a target that was empty)
  --expect FILE             reference values of a newer dump (lines EXPECT_NAME=value; the defaults are dump 2026-09-22)

Environment: KONVENTIX_API_URL, KONVENTIX_API_TOKEN (target); for step 6 also
KONVENTIX_SOURCE_API_URL, KONVENTIX_SOURCE_API_TOKEN; KONVENTIX_BRAND (default sxlan);
KONVENTIX_GITLAB_PROJECT (GitLab project of #380 for glab -R, default konventix/konventix);
KONVENTIX_IDEM_EPOCH (raise it to rerun after a server-side fix replayed a stored failure);
KONVENTIX_BATCH_SIZE (items per request, default 100, at most 500).
EOF
}

# --- Ausgabe und Pruefungen ------------------------------------------------------------------------

say() { printf '%s\n' "$*"; }
die() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
banner() { printf '\n== Step %s: %s%s\n' "$1" "$2" "$( ((DRY)) && printf ' (dry run)' || true )"; }
skipped() { say "  --   skipped in dry run: $*"; }
now_utc() { date -u +%Y-%m-%dT%H:%M:%SZ; }
dry() { ((DRY)); }

loud() {
    {
        printf '\n'
        printf '!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!\n'
        local line
        for line in "$@"; do printf '!!  %s\n' "$line"; done
        printf '!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!!\n'
    } >&2
}

# check LABEL EXPECTED ACTUAL: an empty or different value stops the run.
check() {
    local label=$1 expected=$2 actual=${3-}
    [[ -n $actual ]] || die "check '$label': no value (did the call before it fail?)"
    [[ $actual == "$expected" ]] || die "check '$label': expected '$expected', got '$actual'"
    say "  ok   $label = $actual"
}

# check_ge LABEL MINIMUM ACTUAL: for numbers that include rows the target held before the import.
check_ge() {
    local label=$1 minimum=$2 actual=${3-}
    [[ $actual =~ ^[0-9]+$ ]] || die "check '$label': no number (got '${actual}')"
    ((actual >= minimum)) || die "check '$label': expected at least $minimum, got $actual"
    say "  ok   $label = $actual (>= $minimum)"
}

# backfill_number PATH PATTERN [BODY]: runs the backfill, prints the number that follows PATTERN in its output.
backfill_number() {
    local out body=${3-}
    [[ -n $body ]] || body='{}'
    out=$(api post "$1" --body "$body" --pick data.output) || die "backfill $1 failed"
    [[ $out =~ $2([0-9]+) ]] || die "backfill $1: unexpected output '$out'"
    printf '%s' "${BASH_REMATCH[1]}"
}

# --- Aufrufe -----------------------------------------------------------------------------------------

api() { "$PYTHON" "$HERE/api.py" "$@"; }
to_api() { "$PYTHON" "$HERE/to_api.py" "$@"; }

# api_check LABEL PATH [-q k=v ...] PFAD=SOLL ...: prints api.py's ok/FAIL lines; any FAIL stops.
api_check() {
    local label=$1
    shift
    api check "$@" || die "check '$label' failed (see FAIL lines above)"
}

# count_of PATH [--where X ...]: number of listed rows matching; empty on failure.
count_of() { api get "$@" --count; }

json_field() { "$PYTHON" -c 'import json, sys; print(json.load(open(sys.argv[1]))[sys.argv[2]])' "$1" "$2"; }

state_get() { [[ -f $WORK/state/$1 ]] && cat "$WORK/state/$1" || true; }
state_once() { [[ -f $WORK/state/$1 ]] || printf '%s' "$2" >"$WORK/state/$1"; }

# Consent-pending marks live in the state directory, so a rerun with --from/--to still warns.
pending_set() { printf '%s\n' "$(now_utc)" >"$WORK/state/consent-pending-$1"; }
pending_clear() { rm -f "$WORK/state/consent-pending-$1"; }
pending_list() {
    local f
    for f in "$WORK"/state/consent-pending-*; do
        [[ -e $f ]] && printf '%s ' "${f##*/consent-pending-}"
    done
    return 0
}

# delta N: "+N" against the baseline, plain N when the run was accepted without one.
delta() { if [[ -s $WORK/state/baseline.json ]]; then printf '+%s' "$1"; else printf '%s' "$1"; fi; }

# ensure_baseline: the import summary as it stands BEFORE the first write of the first real run.
# Brand-wide figures (registrations, admissions, claims, quota use) include whatever the target held
# already; the checks of step 8 compare against this snapshot plus the expected delta. Taking it late
# would swallow the run's own writes, so a work directory that has written without one stops.
ensure_baseline() {
    [[ -s $WORK/state/baseline.json ]] && return 0
    if [[ -n $BASELINE_FILE ]]; then
        [[ -s $BASELINE_FILE ]] || die "baseline file '$BASELINE_FILE' is missing or empty"
        cp "$BASELINE_FILE" "$WORK/state/baseline.json"
        return 0
    fi
    if ((ACCEPT_NO_BASELINE)); then
        say "  note: --accept-no-baseline: brand-wide figures are compared absolutely"
        return 0
    fi
    if [[ -f $WORK/state/run-start ]]; then
        die "$WORK has the record of an earlier real run but no state/baseline.json, and a baseline taken now would include that run's writes. Supply the pre-run summary with --baseline-file FILE, or --accept-no-baseline if the target was empty before the first run."
    fi
    api get "$BRAND_PATH/imports/summary" -q "since=$(now_utc)" >"$WORK/state/baseline.json.tmp"
    mv "$WORK/state/baseline.json.tmp" "$WORK/state/baseline.json"
    say "  baseline taken: state/baseline.json"
}

# run_import STEP PATH FILE: dry run first, then (unless --dry-run) for real.
run_import() {
    local step=$1 path=$2 file=$3
    api import "$path" --items "$file" --step "$step" --dry-run
    if ! dry; then
        api import "$path" --items "$file" --step "$step"
    fi
}

# run_write METHOD PATH [api.py options]: dry run first, then (unless --dry-run) for real.
run_write() {
    local method=$1 path=$2
    shift 2
    api "$method" "$path" --dry-run "$@" >/dev/null
    if ! dry; then
        api "$method" "$path" "$@"
    fi
}

# --- Docker / MySQL ---------------------------------------------------------------------------------

mysql_pw() { cat "$WORK/mysql-root-pw"; }
# The root password travels in the environment of the docker client (-e NAME without a value), never in argv.
mysql_q() { MYSQL_PWD=$(mysql_pw) docker exec -i -e MYSQL_PWD "$CONTAINER" mysql -uroot --default-character-set=utf8mb4 -N eventula; }
mysql_running() { docker inspect -f '{{.State.Running}}' "$CONTAINER" 2>/dev/null | grep -qx true; }

require_mysql() {
    mysql_running || die "the throwaway MySQL '$CONTAINER' is not running; run step 1 first (--from 1)"
    [[ -f $WORK/mysql-root-pw ]] || die "$WORK/mysql-root-pw is missing; use the work directory of step 1"
    export EVENTULA_MYSQL_PW_FILE=$WORK/mysql-root-pw EVENTULA_CONTAINER=$CONTAINER
}

# extract OUT ERR COMMAND...: stdout to OUT, stderr (the extractor's check line) to ERR; shown on failure.
extract() {
    local out=$1 err=$2
    shift 2
    if ! "$@" >"$out" 2>"$err"; then
        cat "$err" >&2
        die "the extractor failed: $*"
    fi
}

# --- Schritte -----------------------------------------------------------------------------------------

step_1() {
    banner 1 "dump -> throwaway MySQL, extracts of users and events"
    [[ -n $DUMP && -f $DUMP ]] || die "step 1 needs the dump file (run-migration.sh [options] <dump.sql>)"
    command -v docker >/dev/null || die "docker is not installed"

    if ! mysql_running; then
        [[ -f $WORK/mysql-root-pw ]] || { openssl rand -hex 16 >"$WORK/mysql-root-pw"; chmod 600 "$WORK/mysql-root-pw"; }
        docker rm -f "$CONTAINER" >/dev/null 2>&1 || true
        # Bound to 127.0.0.1: production data must not stand in the network.
        MYSQL_ROOT_PASSWORD=$(mysql_pw) docker run -d --name "$CONTAINER" -e MYSQL_ROOT_PASSWORD -e MYSQL_DATABASE=eventula \
            -p "127.0.0.1:$MYSQL_PORT:3306" mysql:8.4 --skip-log-bin >/dev/null
        local waited=0
        until MYSQL_PWD=$(mysql_pw) docker exec -e MYSQL_PWD "$CONTAINER" mysqladmin ping -uroot --silent 2>/dev/null; do
            sleep 2
            waited=$((waited + 2))
            ((waited < 120)) || die "the throwaway MySQL did not answer within 120 s (docker logs $CONTAINER)"
        done
        MYSQL_PWD=$(mysql_pw) docker exec -i -e MYSQL_PWD "$CONTAINER" mysql -uroot --default-character-set=utf8mb4 eventula <"$DUMP"
    else
        say "  the throwaway MySQL is already running; not reloading the dump"
    fi

    local tables users
    tables=$(printf "select count(*) from information_schema.tables where table_schema='eventula' and table_type='BASE TABLE';\n" | mysql_q)
    users=$(printf 'select count(*) from users;\n' | mysql_q)
    check "dump tables" "$EXPECT_TABLES" "$tables"
    check "dump users" "$EXPECT_DUMP_USERS" "$users"

    require_mysql
    mkdir -p "$WORK/work"
    extract "$WORK/work/users.ndjson" "$WORK/work/users.err" "$PYTHON" "$HERE/extract-users.py"
    check "users extract" "$EXPECT_USERS_LINE" "$(cat "$WORK/work/users.err")"
    extract "$WORK/work/events.ndjson" "$WORK/work/events.err" "$PYTHON" "$HERE/extract-events.py"
    check "events extract" "$EXPECT_EVENTS_LINE" "$(cat "$WORK/work/events.err")"
}

step_2() {
    banner 2 "operator: small-business scheme (§19 UStG)"
    check "operator smallBusinessScheme" true "$(api get operator --pick data.smallBusinessScheme)"
}

step_3() {
    banner 3 "default roles of the brand"
    if dry; then
        skipped "roles:sync (the route cannot run dry); step 4 needs the brand-admin role on the target"
        return 0
    fi
    api post "$BRAND_PATH/roles:sync" --require-in 'data=platform.brand-admin' >/dev/null
    say "  ok   roles synced; platform.brand-admin exists"
}

step_4() {
    banner 4 "accounts"
    [[ -f $WORK/work/users.ndjson ]] || die "work/users.ndjson is missing; run step 1 first"
    mkdir -p "$WORK/payload"
    to_api accounts "$WORK/work/users.ndjson" >"$WORK/payload/accounts.json"
    run_import accounts "$BRAND_PATH/imports/accounts" "$WORK/payload/accounts.json"

    if dry; then
        skipped "summary checks, backfills identity:replay-profiles and identity:announce-social-identities"
        return 0
    fi

    # The consents of step 10 are dated here: the memberships exist from this moment.
    state_once accounts-imported-at "$(now_utc)"
    api_check "accounts summary" "$BRAND_PATH/imports/summary" -q "since=$(state_get run-start)" \
        "data.accounts.imported=$EXPECT_ACCOUNTS" "data.accounts.withSteam=$EXPECT_STEAM" "data.accounts.placeholders=$EXPECT_PLACEHOLDERS"
    check "brand admins" "$EXPECT_ADMINS" "$(count_of "$BRAND_PATH/imports/accounts" -q source=eventula --where 'roles~platform.brand-admin')"
    check "accounts with password" "$EXPECT_WITH_PASSWORD" "$(count_of "$BRAND_PATH/imports/accounts" -q source=eventula --where hasPassword=true)"
    check "unverified accounts" "$EXPECT_PLACEHOLDERS" "$(count_of "$BRAND_PATH/imports/accounts" -q source=eventula --where verified=false)"
    check "accounts that are members" "$EXPECT_ACCOUNTS" "$(count_of "$BRAND_PATH/imports/accounts" -q source=eventula --where member=true)"

    # Backfills count brand-wide, so they include whoever the target held before the import (the operator
    # admin: 254 profiles on a fresh instance). The floor is the imported number, not an exact total.
    check_ge "identity:replay-profiles (Replayed N)" "$EXPECT_ACCOUNTS" \
        "$(backfill_number "$BRAND_PATH/backfills/identity:replay-profiles" 'Replayed ')"
    check_ge "identity:announce-social-identities (Announced N)" "$EXPECT_STEAM" \
        "$(backfill_number "$BRAND_PATH/backfills/identity:announce-social-identities" 'Announced ')"
}

# event_id SLUG: the event's ULID on the target, empty when there is none.
event_id() { api get "$BRAND_PATH/events" --find "slug=$1" --pick id; }

step_5() {
    banner 5 "venue, events, registration types"
    [[ -f $WORK/work/events.ndjson ]] || die "work/events.ndjson is missing; run step 1 first"
    mkdir -p "$WORK/payload"
    to_api venue "$WORK/work/events.ndjson" >"$WORK/payload/venue.json"
    to_api events "$WORK/work/events.ndjson" >"$WORK/payload/events.json"
    to_api types "$WORK/work/events.ndjson" "$WORK/payload" >"$WORK/payload/event-slugs.tsv"

    local venue_slug
    venue_slug=$(json_field "$WORK/payload/venue.json" slug)
    [[ $venue_slug == "$VENUE_SLUG_EXPECTED" ]] || die "the venue slug is '$venue_slug', expected '$VENUE_SLUG_EXPECTED'"

    run_write post "$BRAND_PATH/venues" --body-file "$WORK/payload/venue.json"
    run_import events "$BRAND_PATH/imports/events" "$WORK/payload/events.json"

    local legacy slug eid primary types_total=0 without_grant=0 n
    while IFS=$'\t' read -r legacy slug; do
        eid=$(event_id "$slug")
        if [[ -z $eid ]]; then
            if dry; then
                skipped "event $slug does not exist yet: its venue assignment and registration types cannot be dry-run"
                continue
            fi
            die "event '$slug' is not on the target after the events import"
        fi

        primary=$(api get "$BRAND_PATH/events" --find "slug=$slug" --pick primaryVenue)
        if [[ $primary == "$venue_slug" ]]; then
            say "  ok   $slug: venue $venue_slug is already primary"
        else
            run_write put "$BRAND_PATH/events/$eid/venues/slug:$venue_slug" --body '{"isPrimary": true}'
        fi

        run_import "types-$legacy" "$BRAND_PATH/imports/events/$eid/registration-types" "$WORK/payload/types-$legacy.json"

        if ! dry; then
            n=$(count_of "$BRAND_PATH/events/$eid/registration-types")
            types_total=$((types_total + n))
            n=$(count_of "$BRAND_PATH/events/$eid/registration-types" --where grants:empty)
            without_grant=$((without_grant + n))
        fi
    done <"$WORK/payload/event-slugs.tsv"

    if dry; then
        skipped "event/type counts, venue assignment check, backfill event:replay-details"
        return 0
    fi
    check "events" "$EXPECT_EVENTS" "$(count_of "$BRAND_PATH/events")"
    check "concluded events" "$EXPECT_CONCLUDED" "$(count_of "$BRAND_PATH/events" --where state=concluded)"
    check "published events" "$EXPECT_PUBLISHED" "$(count_of "$BRAND_PATH/events" --where state=published)"
    check "events with the primary venue" "$EXPECT_EVENTS" "$(count_of "$BRAND_PATH/events" --where "primaryVenue=$venue_slug")"
    check "registration types" "$EXPECT_TYPES" "$types_total"
    check "types without a grant (+1 Tisch)" "$EXPECT_TYPES_WITHOUT_GRANT" "$without_grant"
    check_ge "event:replay-details (Re-emitted the lifecycle state of N)" "$EXPECT_EVENTS" \
        "$(backfill_number "$BRAND_PATH/backfills/event:replay-details" 'Re-emitted the lifecycle state of ' '{"withState": true}')"
}

step_6() {
    banner 6 "event setup (categories, seat plan, grants, quotas)"
    if ((SKIP_SETUP)); then
        say "  --   --skip-setup: the event setup stays manual (runbook 2.5)"
        return 0
    fi
    [[ -f $WORK/work/events.ndjson ]] || die "work/events.ndjson is missing; run step 1 first"

    local setup=$WORK/setup.json
    if [[ -n $SETUP_FILE ]]; then
        [[ -f $SETUP_FILE ]] || die "setup file '$SETUP_FILE' does not exist"
        setup=$SETUP_FILE
    else
        [[ -n ${KONVENTIX_SOURCE_API_URL:-} && -n ${KONVENTIX_SOURCE_API_TOKEN:-} ]] ||
            die "step 6 exports the setup from staging: set KONVENTIX_SOURCE_API_URL and KONVENTIX_SOURCE_API_TOKEN, pass --setup-file, or --skip-setup"
        local -a plan_args=()
        local plan
        for plan in ${SETUP_PLANS[@]+"${SETUP_PLANS[@]}"}; do
            plan_args+=(--plan "$plan")
        done
        "$PYTHON" "$HERE/export-setup.py" --out "$setup" --events "$SETUP_EVENTS" ${plan_args[@]+"${plan_args[@]}"}
    fi

    local -a apply_args=(--setup "$setup" --events-ndjson "$WORK/work/events.ndjson" --state "$WORK/state/setup-applied.json")
    if dry; then
        apply_args+=(--dry-run)
    fi
    "$PYTHON" "$HERE/apply-setup.py" "${apply_args[@]}" || die "apply-setup failed (see above)"
}

# text_name / text_requires / text_basis: the decisions per legal text (see the runbook).
text_name() {
    case $1 in
        registration-terms) printf 'Nutzungsbedingungen' ;;
        terms) printf 'Allgemeine Geschäftsbedingungen' ;;
        privacy) printf 'Datenschutzerklärung' ;;
        imprint) printf 'Impressum' ;;
        withdrawal) printf 'Widerrufsbelehrung' ;;
        *) die "no name for the text '$1'" ;;
    esac
}
text_requires() { case $1 in registration-terms | terms) printf true ;; *) printf false ;; esac; }
text_basis() { case $1 in registration-terms | terms | withdrawal) printf contract ;; *) printf legitimate_interest ;; esac; }

policy_brand_query() { [[ $POLICY_SCOPE == brand ]] && printf 'brand=%s' "${KONVENTIX_BRAND:-sxlan}" || printf 'brand='; }
policy_body() {
    local brand=null
    [[ $POLICY_SCOPE == brand ]] && brand="\"${KONVENTIX_BRAND:-sxlan}\""
    printf '{"name": "%s", "slug": "%s", "brand": %s}' "$(text_name "$1")" "$1" "$brand"
}

effective_at() {
    local at=${TEXTS_EFFECTIVE_AT:-$(state_get accounts-imported-at)}
    [[ -n $at ]] || die "no effective date: the accounts import (step 4) has not run in this work directory; pass --texts-effective-at"
    printf '%s' "$at"
}

# draft_text SLUG: policy + draft version; prints nothing, writes the version id to state/version-<slug>.
draft_text() {
    local slug=$1 file=$TEXTS_DIR/$1.md status=0 id
    [[ -s $file ]] || die "the text '$file' is missing or empty"
    mkdir -p "$WORK/payload"
    to_api policy-version "$file" "$TEXTS_VERSION" "$(text_requires "$slug")" "$(text_basis "$slug")" "$slug" >"$WORK/payload/version-$slug.json"
    local -a scope=(-q "$(policy_brand_query)")

    run_write post policies --body "$(policy_body "$slug")"

    api post "policies/slug:$slug/versions" "${scope[@]}" --body-file "$WORK/payload/version-$slug.json" --dry-run >/dev/null || status=$?
    if ((status == 4)) && dry; then
        skipped "version draft of '$slug': the policy does not exist yet (a dry pass does not keep it)"
        return 0
    fi
    ((status == 0)) || die "dry run of the version draft '$slug' failed"
    dry && return 0

    id=$(api post "policies/slug:$slug/versions" "${scope[@]}" --body-file "$WORK/payload/version-$slug.json" --pick data.id)
    [[ -n $id ]] || die "no version id for '$slug'"
    printf '%s' "$id" >"$WORK/state/version-$slug"
    say "  ok   $slug: version $TEXTS_VERSION drafted ($id)"
}

# publish_text SLUG: publishes the drafted version as of the effective date. Returns the api status
# (1 or 4: the server refused, nothing went live; 5: no answer, unknown). A version published by an
# earlier run is not published again.
publish_text() {
    local slug=$1 id at body status=0
    if [[ -f $WORK/state/published-$slug ]]; then
        say "  ok   $slug: already published by an earlier run"
        return 0
    fi
    id=$(state_get "version-$slug")
    [[ -n $id ]] || die "no drafted version of '$slug' in $WORK/state; run step 7 first"
    at=$(effective_at)
    body=$(printf '{"effectiveAt": "%s"}' "$at")
    api post "policies/slug:$slug/versions/$id:publish" -q "$(policy_brand_query)" --body "$body" --require-in 'data.state=published' >/dev/null || status=$?
    ((status == 0)) || return "$status"
    printf '%s\n' "$(now_utc)" >"$WORK/state/published-$slug"
    say "  ok   $slug: published, effective $at"
}

# publish_consent_text SLUG: marks the text pending BEFORE the publish; only a definite refusal (4xx: nothing live) clears it.
publish_consent_text() {
    local slug=$1 status=0
    pending_set "$slug"
    publish_text "$slug" || status=$?
    if ((status == 0)); then
        return 0
    fi
    # Only a definite refusal (api.py exit 1 = HTTP 4xx, 4 = 404) proves nothing went live. Everything else
    # (5 = no definite answer: no response, timeout, 5xx; any other code) keeps the mark.
    if ((status == 1 || status == 4)); then
        pending_clear "$slug"
        die "publishing '$slug' was refused (see above); nothing went live"
    fi
    die "no definite answer while publishing '$slug' (exit $status): it may be live; the pending mark stays, check the console before rerunning"
}

step_7() {
    banner 7 "legal texts (policies and drafts; texts that require consent are published in step 10)"
    if ! dry && ((TEXTS_REVIEWED == 0)); then
        die "step 7 publishes legal texts and refuses to run without --texts-reviewed: a person must have read the converted Markdown in '$TEXTS_DIR' first (convert with --convert-texts)"
    fi
    if dry; then
        say "  note: dry run; the texts need not be reviewed because nothing is published"
    fi

    local slug
    for slug in "${TEXT_SLUGS[@]}"; do
        draft_text "$slug"
    done
    if dry; then
        skipped "publishing (the route needs the id of a kept draft)"
        return 0
    fi

    # A requires-consent text, once effective, gates every account without a consent for it at login
    # (#380: ignoring the policy bindings). Those texts are published in step 10, right before their
    # consents are written. Only the informational texts go out here.
    for slug in "${TEXT_SLUGS[@]}"; do
        if [[ $(text_requires "$slug") == false ]]; then
            publish_text "$slug" || die "publishing '$slug' failed (see above)"
        else
            say "  --   $slug stays a draft until step 10 (it requires consent)"
        fi
    done
}

# prereq_count LABEL EXPECTED COUNT: before a dependent step; in a dry pass a miss only skips it.
prereq() {
    local label=$1 expected=$2 actual=${3-}
    if [[ $actual == "$expected" ]]; then
        return 0
    fi
    if dry; then
        skipped "$label: the target has '${actual:-nothing}' of the $expected it needs (a dry pass does not create them)"
        return 1
    fi
    die "$label: the target has '${actual:-nothing}', expected $expected; an earlier step is incomplete"
}

step_8() {
    banner 8 "registrations and orders"
    [[ -f $WORK/work/events.ndjson ]] || die "work/events.ndjson is missing; run step 1 first"
    local have_accounts have_types=0 eid slug legacy n
    have_accounts=$(count_of "$BRAND_PATH/imports/accounts" -q source=eventula)
    if [[ -f $WORK/payload/event-slugs.tsv ]]; then
        while IFS=$'\t' read -r legacy slug; do
            eid=$(event_id "$slug")
            [[ -n $eid ]] || continue
            n=$(count_of "$BRAND_PATH/events/$eid/registration-types")
            have_types=$((have_types + n))
        done <"$WORK/payload/event-slugs.tsv"
    fi
    prereq "accounts on the target" "$EXPECT_ACCOUNTS" "$have_accounts" || return 0
    prereq "registration types on the target" "$EXPECT_TYPES" "$have_types" || return 0

    require_mysql
    "$PYTHON" "$HERE/maps.py" "$WORK/map" "$WORK/work/events.ndjson"
    MAP_DIR=$WORK/map extract "$WORK/work/sales.ndjson" "$WORK/work/sales.err" "$PYTHON" "$HERE/extract-sales.py"
    local line1 line2
    line1=$(sed -n 1p "$WORK/work/sales.err")
    line2=$(sed -n 2p "$WORK/work/sales.err")
    check "sales extract" "$EXPECT_SALES_LINE" "$line1"
    check "sales per event" "$EXPECT_SALES_EVENTS_LINE" "$line2"
    to_api sales "$WORK/work/sales.ndjson" "$WORK/map" "$WORK/payload"

    run_import registrations "$BRAND_PATH/imports/registrations" "$WORK/payload/registrations.json"
    if dry; then
        local have_regs
        have_regs=$(count_of "$BRAND_PATH/imports/registrations" -q source=eventula)
        prereq "registrations on the target" "$EXPECT_REGISTRATIONS" "$have_regs" || return 0
    fi
    run_import orders "$BRAND_PATH/imports/orders" "$WORK/payload/orders.json"

    if dry; then
        return 0
    fi
    check "registrations imported" "$EXPECT_REGISTRATIONS" "$(count_of "$BRAND_PATH/imports/registrations" -q source=eventula)"
    # Brand-wide figures: baseline (summary before the first write) plus the expected delta. The order
    # figures count legacy-marked orders only, `queuedSince` counts from run start: both stay absolute.
    local -a baseline=()
    [[ -s $WORK/state/baseline.json ]] && baseline=(--baseline "$WORK/state/baseline.json")
    api_check "sales summary" ${baseline[@]+"${baseline[@]}"} "$BRAND_PATH/imports/summary" -q "since=$(state_get run-start)" \
        "data.registrations.byStatus.confirmed=$(delta "$EXPECT_REGISTRATIONS")" \
        "data.registrations.byPaymentStatus.paid=$(delta "$EXPECT_PAID")" "data.registrations.byPaymentStatus.none=$(delta "$EXPECT_NONE")" \
        "data.orders.count=$EXPECT_ORDERS" "data.orders.gross=$EXPECT_GROSS" "data.orders.invoices=0" \
        "data.messages.queuedSince=0" \
        "data.registrations.quotas[name=$SEAT_QUOTA].consumed=$(delta "$EXPECT_QUOTA_CONSUMED")" \
        "data.admissions.issued=$(delta "$EXPECT_ADMISSIONS")" "data.resources.claims.unplaced=$(delta "$EXPECT_UNPLACED")"
}

step_9() {
    banner 9 "read models"
    if dry; then
        skipped "backfills registration:announce-ownership, registration:announce-standing, admission:announce-ownership, event:replay-details"
        return 0
    fi
    # Brand-wide counts: the floor is what this migration made (the target may hold more).
    check_ge "registration:announce-ownership" "$EXPECT_REGISTRATIONS" \
        "$(backfill_number "$BRAND_PATH/backfills/registration:announce-ownership" 'Announced ownership for ')"
    check_ge "registration:announce-standing" "$EXPECT_REGISTRATIONS" \
        "$(backfill_number "$BRAND_PATH/backfills/registration:announce-standing" 'Announced the standing of ')"
    check_ge "admission:announce-ownership" "$EXPECT_ADMISSIONS" \
        "$(backfill_number "$BRAND_PATH/backfills/admission:announce-ownership" 'Announced ownership for ')"
    check_ge "event:replay-details" "$EXPECT_EVENTS" \
        "$(backfill_number "$BRAND_PATH/backfills/event:replay-details" 'Re-emitted the lifecycle state of ' '{"withState": true}')"
}

consent_gate_fixed() {
    ((GATE_FIXED)) && return 0
    command -v glab >/dev/null || return 1
    local out
    out=$(glab issue view "$GATE_ISSUE" -R "${KONVENTIX_GITLAB_PROJECT:-konventix/konventix}" 2>/dev/null) || return 1
    grep -Eiq '^state:[[:space:]]+closed' <<<"$out"
}

# grant_body GRANTED_AT JOINED_BY DRYRUN(true|false)
grant_body() { printf '{"grantedAt": "%s", "joinedBy": "%s", "dryRun": %s}' "$1" "$2" "$3"; }

step_10() {
    banner 10 "consents (each requires-consent text is published immediately before its consents)"
    local joined_by granted_at members granted skipped_n
    joined_by=$(state_get accounts-imported-at)
    if [[ -z $joined_by ]]; then
        if dry; then
            joined_by=$(now_utc)
        else
            die "no import time: the accounts import (step 4) has not run in this work directory"
        fi
    fi
    granted_at=${TEXTS_EFFECTIVE_AT:-$joined_by}

    # 1. registration-terms: every Eventula user accepted it when registering.
    if dry; then
        skipped "publishing registration-terms and granting it (they need a kept draft and kept accounts)"
    else
        # Marked BEFORE the publish: from the moment it is effective every account is gated until granted.
        publish_consent_text registration-terms
    fi

    # grant-imported grants EVERY requires-consent version in force and answers members/granted/skipped
    # summed over those versions, so with exactly one such version granted + skipped == members. Members
    # are brand-wide (the operator admin is one on a fresh instance: 254), hence the floor.
    api post "$BRAND_PATH/consents:grant-imported" -q source=eventula-import --dry-run \
        --body "$(grant_body "$granted_at" "$joined_by" true)" >"$WORK/state/grant-dry.json"
    members=$(api pick "$WORK/state/grant-dry.json" data.members)
    granted=$(api pick "$WORK/state/grant-dry.json" data.granted)
    skipped_n=$(api pick "$WORK/state/grant-dry.json" data.skipped)
    say "  dry run: $members members, $granted to grant, $skipped_n already on record"
    if dry; then
        skipped "grant-imported for real and the checks on its numbers"
        return 0
    fi
    check_ge "members covered by grant-imported" "$EXPECT_ACCOUNTS" "$members"
    check "exactly one required version (granted + skipped = members)" "$members" "$((granted + skipped_n))"

    api post "$BRAND_PATH/consents:grant-imported" -q source=eventula-import \
        --body "$(grant_body "$granted_at" "$joined_by" false)" >/dev/null
    pending_clear registration-terms
    say "  ok   registration-terms granted ($granted new), dated $granted_at"

    # 2. terms (purchase AGB): 201 buyers accepted it. Only after #380 is closed.
    if ! consent_gate_fixed; then
        loud "#$GATE_ISSUE is still open: the consent gate ignores the policy bindings, so publishing the purchase AGB" \
             "('terms') now would demand it from ALL accounts at login, including the ones who never bought." \
             "The wrapper leaves 'terms' as a DRAFT and imports no purchase-AGB consents." \
             "After #$GATE_ISSUE is fixed: rerun with --from 10 --consent-gate-fixed (publishes 'terms' and imports the $EXPECT_BUYERS buyers' consents together)." \
             "If you publish it by hand anyway, import the consents in the same minute, before go-live."
        return 0
    fi

    [[ -s $WORK/payload/buyers.json ]] || die "payload/buyers.json is missing; run step 8 first"
    check "buyers" "$EXPECT_BUYERS" "$("$PYTHON" -c 'import json,sys; print(len(json.load(open(sys.argv[1]))))' "$WORK/payload/buyers.json")"
    # A second required version now would be granted to everybody by a rerun of grant-imported; the
    # check above (one version only) is what stops that, so `terms` is published after it.
    to_api consents terms "$granted_at" "$WORK/payload/buyers.json" >"$WORK/payload/consents-terms.json"
    publish_consent_text terms
    run_import consents-terms "$BRAND_PATH/imports/consents" "$WORK/payload/consents-terms.json"
    pending_clear terms
    # Rows are per policy, version and capture context (the import's source is "eventula").
    api_check "purchase-AGB consents" "$BRAND_PATH/consents/summary" "data[policy=terms,captureContext=eventula].count=$EXPECT_BUYERS"
}

step_11() {
    banner 11 "go-live checklist (stays manual)"
    cat <<'EOF'
  The migration is done. Everything below is a decision of a person, in the console:

  [ ] Event SX31 public (visibility unlisted -> public)
  [ ] SX31 types: settlement external -> instant, visibility link -> public
      (only after the quotas count the imported SX31 tickets; the four "SX30 Special" stay sold out)
  [ ] Publish the seat plan (it was imported as a draft)
  [ ] Footer links to imprint and privacy; the imprint text is a policy, the footer links to it
  [ ] If 'terms' is still a draft (#380 open): fix #380 first, then rerun --from 10 --consent-gate-fixed
  [ ] Mail transport back to the real one, queue running (runbook "Vorbedingungen")
  [ ] Welcome mail to all accounts (runbook step 4, #158): the point of no return
EOF
    if ! dry && ((KEEP_MYSQL == 0)) && mysql_running; then
        docker rm -f "$CONTAINER" >/dev/null
        say "  the throwaway MySQL is removed (the extracts in $WORK still hold names and password hashes: delete them after the cutover)"
    fi
}

step_12() {
    banner 12 "help: categories and questions (FAQ module)"
    [[ -s $WORK/work/help.ndjson ]] || die "work/help.ndjson is missing; run --extract-help first (needs the throwaway MySQL, so before step 11 removes it)"
    ls "$HELP_DIR"/*.md >/dev/null 2>&1 || die "no <id>.md in $HELP_DIR; run --convert-help and read the result"
    if ! dry && ((HELP_REVIEWED == 0)); then
        die "step 12 creates help texts and refuses to run without --help-reviewed: a person must have read the converted Markdown in '$HELP_DIR' first (convert with --convert-help)"
    fi

    mkdir -p "$WORK/payload/help"
    to_api help "$WORK/work/help.ndjson" "$HELP_DIR" "$WORK/payload/help" >"$WORK/payload/help/files.tsv"

    local kind file entries_skipped=0
    while IFS=$'\t' read -r kind file; do
        if [[ $kind == entries ]] && dry && ! categories_present; then
            entries_skipped=$((entries_skipped + 1))
            continue
        fi
        run_write post "$BRAND_PATH/faq/$kind" --body-file "$file"
    done <"$WORK/payload/help/files.tsv"

    if dry; then
        ((entries_skipped == 0)) || skipped "$entries_skipped entry dry run(s): their categories do not exist yet"
        skipped "counts and slug comparison"
        return 0
    fi

    # Only the imported rows count: the brand may hold categories and questions made by hand in the console.
    check "faq categories" "$EXPECT_HELP_CATEGORIES" "$(count_of "$BRAND_PATH/faq/categories" --where 'reference^=eventula:help-')"
    check "faq entries" "$EXPECT_HELP_ENTRIES" "$(count_of "$BRAND_PATH/faq/entries" --where 'reference^=eventula:help-')"
    "$PYTHON" "$HERE/verify-help.py" "$WORK/work/help.ndjson" || die "verify-help failed (see FAIL lines above)"
}

# categories_present: the target already holds the categories this step creates (a dry pass cannot create them).
categories_present() {
    local n
    n=$(count_of "$BRAND_PATH/faq/categories" --where 'reference^=eventula:help-')
    [[ $n =~ ^[0-9]+$ ]] && ((n >= EXPECT_HELP_CATEGORIES))
}

# --- Ablauf --------------------------------------------------------------------------------------------------

on_exit() {
    local status=$?
    local pending
    pending=$(pending_list)
    if [[ -n $pending ]]; then
        loud "A REQUIRED TEXT IS PUBLISHED BUT ITS CONSENTS ARE NOT WRITTEN: ${pending}" \
             "Every account without a consent for it is asked at login, or locked out of checkout." \
             "Rerun with --from 10 on this work directory before anybody can log in."
    fi
    if ((status != 0)) && [[ -n $WORK ]]; then
        printf '\nstopped (exit %s); rerun the failed step with: --work %s --from <step>\n' "$status" "$WORK" >&2
    fi
}

parse_args() {
    while (($#)); do
        case $1 in
            --dry-run) DRY=1 ;;
            --from) FROM=${2:?--from needs a step number}; shift ;;
            --to) TO=${2:?--to needs a step number}; shift ;;
            --work) WORK=${2:?--work needs a directory}; shift ;;
            --texts-dir) TEXTS_DIR=${2:?--texts-dir needs a directory}; shift ;;
            --texts-reviewed) TEXTS_REVIEWED=1 ;;
            --help-dir) HELP_DIR=${2:?--help-dir needs a directory}; shift ;;
            --help-reviewed) HELP_REVIEWED=1 ;;
            --extract-help) EXTRACT_HELP=1 ;;
            --convert-help) CONVERT_HELP=1 ;;
            --step)
                case ${2:-} in
                    help) FROM=12; TO=12 ;;
                    *) die "--step knows only: help" ;;
                esac
                shift ;;
            --convert-texts) CONVERT_TEXTS=1 ;;
            --texts-version) TEXTS_VERSION=${2:?--texts-version needs a label}; shift ;;
            --texts-effective-at) TEXTS_EFFECTIVE_AT=${2:?--texts-effective-at needs a timestamp}; shift ;;
            --policy-scope) POLICY_SCOPE=${2:?--policy-scope needs brand or operator}; shift ;;
            --consent-gate-fixed) GATE_FIXED=1 ;;
            --setup-file) SETUP_FILE=${2:?--setup-file needs a file}; shift ;;
            --setup-events) SETUP_EVENTS=${2:?--setup-events needs a list}; shift ;;
            --setup-plan) SETUP_PLANS+=("${2:?--setup-plan needs EVENT=ULID}"); shift ;;
            --skip-setup) SKIP_SETUP=1 ;;
            --keep-mysql) KEEP_MYSQL=1 ;;
            --baseline-file) BASELINE_FILE=${2:?--baseline-file needs a file}; shift ;;
            --accept-no-baseline) ACCEPT_NO_BASELINE=1 ;;
            --expect) EXPECT_FILE=${2:?--expect needs a file}; shift ;;
            -h | --help) usage; exit 0 ;;
            -*) usage >&2; die "unknown option $1" ;;
            *) [[ -z $DUMP ]] || die "only one dump file"; DUMP=$1 ;;
        esac
        shift
    done
    [[ $FROM =~ ^[0-9]+$ && $TO =~ ^[0-9]+$ ]] || die "--from and --to are step numbers"
    ((FROM >= 1 && TO <= 12 && FROM <= TO)) || die "steps run from 1 to 12"
    [[ $POLICY_SCOPE == brand || $POLICY_SCOPE == operator ]] || die "--policy-scope is brand or operator"
    load_expectations
}

# load_expectations: --expect FILE overrides the reference values; only known EXPECT_ names, read as
# plain values (the file is never sourced). Afterwards every reference value is read-only.
load_expectations() {
    local -a names=(EXPECT_TABLES EXPECT_DUMP_USERS EXPECT_USERS_LINE EXPECT_EVENTS_LINE EXPECT_SALES_LINE
        EXPECT_SALES_EVENTS_LINE EXPECT_ACCOUNTS EXPECT_STEAM EXPECT_PLACEHOLDERS EXPECT_ADMINS EXPECT_WITH_PASSWORD
        EXPECT_EVENTS EXPECT_CONCLUDED EXPECT_PUBLISHED EXPECT_TYPES EXPECT_TYPES_WITHOUT_GRANT EXPECT_REGISTRATIONS
        EXPECT_PAID EXPECT_NONE EXPECT_ORDERS EXPECT_GROSS EXPECT_ADMISSIONS EXPECT_UNPLACED EXPECT_QUOTA_CONSUMED
        EXPECT_BUYERS EXPECT_HELP_LINE EXPECT_HELP_CATEGORIES EXPECT_HELP_ENTRIES EXPECT_HELP_IMAGES)
    if [[ -n $EXPECT_FILE ]]; then
        [[ -f $EXPECT_FILE ]] || die "expect file '$EXPECT_FILE' does not exist"
        local line name value known n
        while IFS= read -r line || [[ -n $line ]]; do
            [[ -z ${line//[[:space:]]/} || $line == \#* ]] && continue
            [[ $line =~ ^(EXPECT_[A-Z_]+)=(.*)$ ]] || die "expect file: not a NAME=value line: $line"
            name=${BASH_REMATCH[1]}
            value=${BASH_REMATCH[2]}
            [[ $value =~ ^\'(.*)\'$ ]] && value=${BASH_REMATCH[1]}
            known=0
            for n in "${names[@]}"; do [[ $n == "$name" ]] && known=1; done
            ((known)) || die "expect file: unknown name $name"
            printf -v "$name" '%s' "$value"
        done <"$EXPECT_FILE"
        say "reference values from $EXPECT_FILE"
    fi
    readonly "${names[@]}"
}

convert_texts() {
    command -v pandoc >/dev/null || die "pandoc is not installed"
    local html slug count=0
    for html in "$TEXTS_DIR"/*.html; do
        [[ -e $html ]] || die "no <slug>.html in $TEXTS_DIR"
        slug=$(basename "$html" .html)
        pandoc -f html -t gfm-raw_html --wrap=none -o "$TEXTS_DIR/$slug.md" "$html"
        say "converted $slug.html -> $slug.md"
        count=$((count + 1))
    done
    say "$count text(s) converted. Read every .md, then run step 7 with --texts-reviewed."
}

extract_help() {
    require_mysql
    mkdir -p "$WORK/work"
    extract "$WORK/work/help.ndjson" "$WORK/work/help.err" "$PYTHON" "$HERE/extract-help.py" --html-dir "$HELP_DIR"
    check "help extract" "$EXPECT_HELP_LINE" "$(cat "$WORK/work/help.err")"
    say "extracted; now: --convert-help"
}

convert_help() {
    command -v pandoc >/dev/null || die "pandoc is not installed"
    local html count=0
    for html in "$HELP_DIR"/*.html; do
        [[ -e $html ]] || die "no <id>.html in $HELP_DIR; run --extract-help first"
        "$PYTHON" "$HERE/extract-help.py" --convert "$html" || die "converting $html failed"
        count=$((count + 1))
    done
    say "$count text(s) converted. Read every .md (the flags above say where to look), then run --step help --help-reviewed."
}

main() {
    parse_args "$@"
    trap on_exit EXIT

    if [[ -z $WORK ]]; then
        WORK=$(mktemp -d)
        say "work directory: $WORK (pass --work $WORK for every rerun)"
    fi
    mkdir -p "$WORK/work" "$WORK/state" "$WORK/map" "$WORK/payload"
    [[ -n $TEXTS_DIR ]] || TEXTS_DIR=$WORK/texts
    [[ -n $HELP_DIR ]] || HELP_DIR=$WORK/help

    if ((CONVERT_TEXTS)); then
        convert_texts
        return 0
    fi

    if ((EXTRACT_HELP)); then
        extract_help
        return 0
    fi
    if ((CONVERT_HELP)); then
        convert_help
        return 0
    fi

    if ((TO >= 2)); then
        [[ -n ${KONVENTIX_API_URL:-} ]] || die "KONVENTIX_API_URL is not set"
        [[ -n ${KONVENTIX_API_TOKEN:-} ]] || die "KONVENTIX_API_TOKEN is not set"
    fi
    if dry; then
        say "DRY RUN: every supported call runs with dryRun=true; nothing persists. Read 'Was ein Trockenlauf beweist' in the runbook."
    elif ((TO >= 2 && FROM <= 11)); then
        # (step 12 alone writes no brand-wide counts, so it needs neither the baseline nor the run start)
        # Run start and baseline belong together: the first real run that can write. A later run on the
        # same work directory keeps both (documented in the runbook).
        ensure_baseline
        state_once run-start "$(now_utc)"
    fi

    local n
    for ((n = FROM; n <= TO; n++)); do
        "step_$n"
    done
    say ""
    say "steps $FROM-$TO done$( ((DRY)) && printf ' (dry run)' || true )."
}

main "$@"
