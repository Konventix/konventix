#!/bin/sh
# Renders the k6 load-test Job and its script ConfigMap for one tier to
# stdout. It applies nothing and talks to no cluster — piping the output
# into `kubectl apply` is the operator's go (tests/Load/README.md).
#
#   tests/Load/k8s/render.sh 1000 > /tmp/loadtest-1000.yaml
#
# Required environment (printed by `php artisan konventix:load-test prepare`):
#   BASE_URL EVENT_SLUG EVENT_ID TYPE_ID PRODUCT_SLUG USER_COUNT
# Optional:
#   RAMP_UP (1m)  HOLD (20m)  START_DELAY seconds from render to start (120)
#   INGRESS_IP  pin BASE_URL's host to this address in the shards (on dev:
#               kubectl -n ingress-public get svc ingress-nginx-public-controller
#               -o jsonpath='{.spec.clusterIP}')
set -eu

usage() {
    echo "usage: $0 <target VUs, e.g. 1000|2500|5000|10000>" >&2
    exit 64
}

[ $# -eq 1 ] || usage
TARGET_VUS=$1
case "$TARGET_VUS" in
    '' | *[!0-9]*) usage ;;
esac
[ "$TARGET_VUS" -gt 0 ] || usage

for name in BASE_URL EVENT_SLUG EVENT_ID TYPE_ID PRODUCT_SLUG USER_COUNT; do
    eval "value=\${$name:-}"
    if [ -z "$value" ]; then
        echo "$name is not set (see konventix:load-test prepare)" >&2
        exit 64
    fi
done

here=$(cd "$(dirname "$0")" && pwd)
script="$here/../ticket-rush.js"

SHARD_SIZE=2500
SHARDS=$(( (TARGET_VUS + SHARD_SIZE - 1) / SHARD_SIZE ))
RAMP_UP=${RAMP_UP:-1m}
HOLD=${HOLD:-20m}
START_DELAY=${START_DELAY:-120}
START_AT=$(( $(date +%s) + START_DELAY ))

# Seconds of a k6 duration such as 90s, 20m or 1h (whole units only).
seconds() {
    case "$1" in
        *h) echo $(( ${1%h} * 3600 )) ;;
        *m) echo $(( ${1%m} * 60 )) ;;
        *s) echo "${1%s}" ;;
        *) echo "unsupported duration $1 (use s, m or h)" >&2; exit 64 ;;
    esac
}

# Start delay + ramp-up + hold + ramp-down (30 s) + graceful stops and the
# summary, plus ten minutes of slack.
DEADLINE=$(( START_DELAY + $(seconds "$RAMP_UP") + $(seconds "$HOLD") + 30 + 60 + 600 ))

# INGRESS_IP (optional): the address BASE_URL's host resolves to inside the
# shards, e.g. ingress-nginx-public's ClusterIP. Empty keeps cluster DNS.
HOST=$(echo "$BASE_URL" | sed -e 's|^[a-z]*://||' -e 's|[:/].*$||')
if [ -n "${INGRESS_IP:-}" ]; then
    HOST_ALIASES="[{ip: \"$INGRESS_IP\", hostnames: [\"$HOST\"]}]"
else
    HOST_ALIASES="[]"
fi

if [ "$(( SHARDS *((TARGET_VUS + SHARDS - 1) / SHARDS) ))" -gt "$USER_COUNT" ]; then
    echo "USER_COUNT $USER_COUNT is too small for $TARGET_VUS VUs over $SHARDS shard(s)" >&2
    exit 64
fi

cat <<YAML
apiVersion: v1
kind: ConfigMap
metadata:
  name: konventix-loadtest-script
  namespace: konventix
  labels:
    app.kubernetes.io/name: konventix-loadtest
    app.kubernetes.io/part-of: konventix
    konventix.de/load-test: "true"
data:
  ticket-rush.js: |
YAML
sed 's/^/    /' "$script"
echo '---'
sed \
    -e "s|__TIER__|$TARGET_VUS|g" \
    -e "s|__TARGET_VUS__|$TARGET_VUS|g" \
    -e "s|__SHARDS__|$SHARDS|g" \
    -e "s|__DEADLINE__|$DEADLINE|g" \
    -e "s|__START_AT__|$START_AT|g" \
    -e "s|__BASE_URL__|$BASE_URL|g" \
    -e "s|__EVENT_SLUG__|$EVENT_SLUG|g" \
    -e "s|__EVENT_ID__|$EVENT_ID|g" \
    -e "s|__TYPE_ID__|$TYPE_ID|g" \
    -e "s|__PRODUCT_SLUG__|$PRODUCT_SLUG|g" \
    -e "s|__USER_COUNT__|$USER_COUNT|g" \
    -e "s|__RAMP_UP__|$RAMP_UP|g" \
    -e "s|__HOLD__|$HOLD|g" \
    -e "s|__HOST_ALIASES__|$HOST_ALIASES|g" \
    "$here/k6-job.yaml"
