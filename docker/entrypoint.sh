#!/bin/sh
set -e

# Every role starts here (ADR-0049 §2, amended 2026-10-12): the image's
# ENTRYPOINT, with the role command as its arguments. A consumer that replaces
# the ENTRYPOINT instead of CMD (Kubernetes `command:`) skips all of this and
# runs without any cache — which is how the cluster ran until chart 0.24.0.
#
# What is built where:
# - at image build, read-only under /opt/konventix-cache: the event map
#   (APP_EVENTS_CACHE points there) and a seed of the compiled Blade views;
# - here, at every start: config:cache and route:cache, because both freeze
#   the deployment — the environment, and the routes Livewire names after a
#   hash of APP_KEY and Horizon/Pulse place under configured paths.

# bootstrap/cache may be an empty mount — seed it with the build-time package
# manifests first, or artisan cannot boot.
if [ ! -f bootstrap/cache/packages.php ]; then
    cp /opt/bootstrap-cache/*.php bootstrap/cache/
fi

if [ "${KONVENTIX_RUNTIME_CACHES:-false}" = "true" ]; then
    # Rollback for one release (0.24.0 spec §6): the pre-0.24.0 behaviour,
    # every cache built here into the writable paths. Unset in this shell,
    # so `exec` below hands the role the same environment and it reads the
    # event map from bootstrap/cache, not the image's.
    unset APP_EVENTS_CACHE
else
    # The compiled-view seed, copied into the writable compiled path while it
    # holds no compiled view yet (an emptyDir in the chart; a restarted
    # container keeps what it compiled). `-p` keeps the build-time mtimes,
    # newer than the sources', so Blade takes the copies as fresh.
    compiled="${VIEW_COMPILED_PATH:-storage/framework/views}"
    if [ -d /opt/konventix-cache/views ] && [ -d "$compiled" ] \
        && [ -z "$(find "$compiled" -maxdepth 1 -name '*.php' -print)" ]; then
        cp -pR /opt/konventix-cache/views/. "$compiled"/
    fi
fi

php artisan config:cache
php artisan route:cache

if [ "${KONVENTIX_RUNTIME_CACHES:-false}" = "true" ]; then
    php artisan view:cache
    php artisan event:cache
fi

# The role command becomes PID 1 so SIGTERM reaches Octane/Horizon directly.
exec "$@"
