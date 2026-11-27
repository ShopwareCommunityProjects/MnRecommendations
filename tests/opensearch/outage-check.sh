#!/usr/bin/env bash
# The R6 outage check of FEAT-0009: requests the rule-based surfaces of the perf seed while
# OpenSearch is healthy, stopped, paused or switched off for core, and keeps the raw output on the
# Docker host. Runs on the Docker host from the plugin repository, inside a locked shop slot with
# the switch on. See tests/opensearch/README.md ("Outage check").
#
#   tests/opensearch/outage-check.sh <healthy|stopped|paused|database> --out <host dir> [--max-time=<s>] [--app-env=prod|dev]
#   tests/opensearch/outage-check.sh recover
#
# Refuses to run unless the shop lock (/tmp/mn-shop-lock in the shop container) exists,
# `switch.sh status` says "state: on", the 1,000-product perf seed exists, and the shop's copy of
# outage-check.php is the same as this repository's (sync first).
#
# One pass: prepare (placements cart, offcanvasCart, checkout and the product's layout point to
# the setup "MNPERF ruleBased"; customer sessions with 10 products in the storefront and Store API
# carts), phase "before" (OpenSearch healthy), cache:clear:http, the mode's change, phase "during",
# the change undone, phase "after" (the HTTP cache is not cleared: shows whether a page rendered
# during the outage was stored), restore, cache:clear:http.
#   healthy   no change (a control: every phase like "before")
#   stopped   docker stop mn-opensearch (connection refused), docker start afterwards
#   paused    docker pause mn-opensearch (a hang: connections accepted, no answer), docker unpause
#   database  SHOPWARE_ES_ENABLED=0 appended to .env.local (saved first, restored byte for byte)
# Every request is capped at --max-time seconds (default 30, curl's --max-time); a hang is
# recorded as timedOut: true. Each timed-out request keeps a PHP-FPM worker busy until OpenSearch
# answers again.
# --app-env=prod|dev appends APP_ENV for the whole pass (prod: core's HTTP cache as in a live shop),
# with cache clear and PHP-FPM reload; .env.local is restored byte for byte at the end.
#
# Output in --out (on the host, never only in the container): outage-<time>-<mode>.json (the
# pass), .ndjson (the raw lines of every request as they were written) and .log (everything this
# script printed). A trap (EXIT, INT, TERM, HUP) always starts or unpauses mn-opensearch, restores
# .env.local, the placements and the layout. After `kill -9` run `outage-check.sh recover`.
#
# Environment: MN_SHOP_CONTAINER (required: the name of your shop container), MN_SHOP_ROOT (/var/www/html),
# MN_OPENSEARCH_CONTAINER (mn-opensearch), MN_SHOP_LOCK (/tmp/mn-shop-lock),
# MN_STOREFRONT_URL (http://localhost, seen from the shop container).
set -u -o pipefail

SCRIPT_DIR=$(cd "$(dirname "$0")" && pwd)
SHOP=${MN_SHOP_CONTAINER:-}
ROOT=${MN_SHOP_ROOT:-/var/www/html}
OS_CONTAINER=${MN_OPENSEARCH_CONTAINER:-mn-opensearch}
LOCK=${MN_SHOP_LOCK:-/tmp/mn-shop-lock}
STOREFRONT=${MN_STOREFRONT_URL:-http://localhost}
OS_URL=http://127.0.0.1:9200
PHP_SCRIPT="$ROOT/custom/plugins/MnRecommendations/tests/opensearch/outage-check.php"
WORK_DIR="$ROOT/var/mn-outage-check"
ENV_SAVE_DIR="$ROOT/var/mn-outage-check-env"
ENV_FILE="$ROOT/.env.local"

if [ -z "$SHOP" ]; then
    echo 'MN_SHOP_CONTAINER is not set: set it to the name of your shop container, for example MN_SHOP_CONTAINER=my-shop tests/opensearch/outage-check.sh healthy --out <dir>' >&2
    exit 2
fi

# switch.sh (status checks) reads the same variables
export MN_SHOP_CONTAINER=$SHOP MN_OPENSEARCH_CONTAINER=$OS_CONTAINER

log() { printf '[%s] %s\n' "$(date +%H:%M:%S%z)" "$*" >&2; }
fail() { log "ERROR: $*"; exit 1; }

shop() { docker exec -u www-data -w "$ROOT" "$SHOP" sh -c "$1"; }
# a script from stdin inside the shop container, with arguments (no host-side quoting)
shop_script() { docker exec -i -u www-data -w "$ROOT" "$SHOP" sh -s -- "$@"; }
# a step of outage-check.php; arguments are passed as they are
shop_php() { docker exec -u www-data -w "$ROOT" -e "MN_SHOP_LOCK=$LOCK" -e "MN_STOREFRONT_URL=$STOREFRONT" "$SHOP" php "$PHP_SCRIPT" "$ROOT" "$@"; }

os_get() { shop "curl -s -m 5 '$OS_URL$1'"; }
os_state() { docker inspect -f '{{.State.Status}}' "$OS_CONTAINER" 2>/dev/null; }

# waits until OpenSearch answers green or yellow and the product alias exists
wait_for_opensearch() {
    local waited=0 health=''
    while [ $waited -lt 180 ]; do
        health=$(os_get '/_cluster/health' 2>/dev/null | sed -n 's/.*"status":"\([a-z]*\)".*/\1/p')
        if { [ "$health" = green ] || [ "$health" = yellow ]; } && os_get '/_cat/aliases?h=alias' 2>/dev/null | grep -q '_product$'; then
            log "OpenSearch answers (cluster $health, product alias present)"
            return 0
        fi
        sleep 2
        waited=$((waited + 2))
    done
    log "ERROR: OpenSearch did not answer within 180 s"
    return 1
}

fpm_reload() {
    local version
    version=$(docker exec "$SHOP" sh -c "ps -eo args | sed -n 's#^php-fpm: master process (/etc/php/\([0-9.]*\)/fpm.*#\1#p' | head -1")
    [ -n "$version" ] || { log 'ERROR: no PHP-FPM master process found'; return 1; }
    docker exec -u root "$SHOP" service "php$version-fpm" reload >/dev/null || return 1
    log "PHP-FPM $version reloaded"
}

clear_caches() {
    # LRN-0016: cache:clear doesn't rebuild the compiled containers
    shop 'rm -f var/cache/dev_*/Shopware_Core_Kernel*Container.php* var/cache/prod_*/Shopware_Core_Kernel*Container.php*' || return 1
    shop 'php bin/console cache:clear --no-interaction >/dev/null' || return 1
}

warm_up() {
    local code
    code=$(shop "curl -s -o /dev/null -m 180 -w '%{http_code}' '$STOREFRONT/'")
    log "Storefront warmed up: HTTP $code"
}

clear_http_cache() {
    shop 'php bin/console cache:clear:http --no-interaction >/dev/null' && log 'HTTP cache cleared'
}

# --------------------------------------------------------------------------------- .env.local
# Two saved copies in $ENV_SAVE_DIR, each with its SHA-256 (manifest written last):
#   original  .env.local before the pass (or "absent"); restored at the end
#   stage     .env.local with the pass's APP_ENV line (--app-env); restored after the database mode
env_save() {
    shop_script "$ENV_SAVE_DIR" "$ENV_FILE" "$1" <<'SH'
set -e
dir=$1; file=$2; name=$3
[ -d "$dir" ] || mkdir -m 700 "$dir"
if [ -e "$file" ]; then
    cp -p "$file" "$dir/$name"
    hash=$(sha256sum "$file" | cut -d' ' -f1)
    [ "$(sha256sum "$dir/$name" | cut -d' ' -f1)" = "$hash" ]
    echo "$hash" > "$dir/$name.sha256.tmp"
else
    echo absent > "$dir/$name.sha256.tmp"
fi
mv "$dir/$name.sha256.tmp" "$dir/$name.sha256"
SH
}

# Restores .env.local from a saved copy and checks it; changes nothing (exit 3) when the manifest
# or the copy is missing or damaged. Restoring "original" removes the saved copies.
env_restore() {
    shop_script "$ENV_SAVE_DIR" "$ENV_FILE" "$1" <<'SH'
set -e
dir=$1; file=$2; name=$3
problem() { echo "$*" >&2; exit 3; }
[ -f "$dir/$name.sha256" ] || problem "no manifest $dir/$name.sha256"
value=$(cat "$dir/$name.sha256")
if [ "$value" = absent ]; then
    rm -f "$file"
else
    echo "$value" | grep -Eq '^[0-9a-f]{64}$' || problem "the manifest of $name is no SHA-256"
    [ "$(sha256sum "$dir/$name" | cut -d' ' -f1)" = "$value" ] || problem "the saved copy $name doesn't match its manifest"
    cp -p "$dir/$name" "$file"
    [ "$(sha256sum "$file" | cut -d' ' -f1)" = "$value" ]
fi
if [ "$name" = original ]; then rm -rf "$dir"; fi
SH
}

# appends lines to .env.local (the first one a marker comment)
env_append() {
    shop_script "$ENV_FILE" "$@" <<'SH'
set -e
file=$1; shift
if [ -s "$file" ] && [ -n "$(tail -c 1 "$file")" ]; then echo >> "$file"; fi
printf '%s\n' "$@" >> "$file"
SH
}

env_changed() {
    clear_caches || return 1
    fpm_reload || return 1
    warm_up
}

# --------------------------------------------------------------------------------- the pass
MODE=''
OUT=''
MAX_TIME=30
APP_ENV_OVERRIDE=''
PREPARED=0
CHANGED=0
RECOVERED=0
ENV_SAVED=0
SUMMARIZED=0
REQUEST_PID=''
RAW=''
JSON=''

summarize() {
    [ "$SUMMARIZED" = 0 ] && [ -n "$RAW" ] && [ -f "$RAW" ] || return 0
    SUMMARIZED=1
    if docker exec -i -u www-data -w "$ROOT" "$SHOP" php "$PHP_SCRIPT" "$ROOT" summarize "--mode=$MODE" < "$RAW" > "$JSON.tmp"; then
        mv "$JSON.tmp" "$JSON"
        log "Pass written to $JSON"
    else
        log "ERROR: summarizing failed; the raw lines stay in $RAW"
    fi
}

# undoes the mode's change
undo_change() {
    [ "$CHANGED" = 1 ] && [ "$RECOVERED" = 0 ] || return 0
    local failed=0
    case $MODE in
        stopped|paused)
            case $(os_state) in
                paused) log "Unpausing $OS_CONTAINER"; docker unpause "$OS_CONTAINER" >/dev/null || failed=1 ;;
                exited|created) log "Starting $OS_CONTAINER"; docker start "$OS_CONTAINER" >/dev/null || failed=1 ;;
            esac
            wait_for_opensearch || failed=1
            ;;
        database)
            if [ "$ENV_SAVED" = 1 ]; then
                log 'Removing SHOPWARE_ES_ENABLED=0 from .env.local'
                local copy=original
                [ -n "$APP_ENV_OVERRIDE" ] && copy=stage
                if env_restore "$copy"; then
                    [ "$copy" = original ] && ENV_SAVED=0
                    env_changed || failed=1
                else
                    log "ERROR: restoring .env.local failed; the saved copies stay in $ENV_SAVE_DIR"
                    failed=1
                fi
            fi
            ;;
    esac
    [ "$failed" = 0 ] && RECOVERED=1
    return $failed
}

cleanup() {
    local code=$?
    trap - EXIT
    trap '' INT TERM HUP
    if [ -n "$REQUEST_PID" ]; then
        kill "$REQUEST_PID" 2>/dev/null
        # killing the local docker client doesn't stop the process in the container
        shop "pkill -f '[o]utage-check\.php .* request' >/dev/null 2>&1"
        REQUEST_PID=''
    fi
    local failed=0
    undo_change || failed=1
    if [ "$PREPARED" = 1 ]; then
        if [ "$RECOVERED" = 1 ] || [ "$CHANGED" = 0 ]; then
            log 'Restoring placements and layout'
            shop_php restore || failed=1
            clear_http_cache || failed=1
        else
            log 'ERROR: OpenSearch or .env.local is not back: placements and layout NOT restored. Fix it, then run outage-check.sh recover.'
            failed=1
        fi
    fi
    if [ "$ENV_SAVED" = 1 ] && { [ "$RECOVERED" = 1 ] || [ "$CHANGED" = 0 ]; }; then
        log 'Restoring .env.local'
        if env_restore original; then
            ENV_SAVED=0
            env_changed || failed=1
        else
            log "ERROR: restoring .env.local failed; the saved copies stay in $ENV_SAVE_DIR"
            failed=1
        fi
    fi
    summarize
    "$SCRIPT_DIR/switch.sh" status >&2 || true
    if [ "$failed" = 1 ]; then
        log 'Cleanup incomplete: run tests/opensearch/outage-check.sh recover'
        exit 1
    fi
    exit "$code"
}

on_signal() {
    log "Interrupted ($1)"
    exit 130
}

# one phase's requests, appended to the raw file on the host; in the background so a signal
# interrupts the wait at once
run_phase() {
    log "Phase $1"
    shop_php request "--phase=$1" "--mode=$MODE" "--max-time=$MAX_TIME" >> "$RAW" &
    REQUEST_PID=$!
    wait "$REQUEST_PID" || { REQUEST_PID=''; fail "Phase $1 failed"; }
    REQUEST_PID=''
}

apply_change() {
    CHANGED=1
    case $MODE in
        healthy) log 'healthy: no change' ;;
        stopped) log "Stopping $OS_CONTAINER"; docker stop "$OS_CONTAINER" >/dev/null || fail 'docker stop failed' ;;
        paused) log "Pausing $OS_CONTAINER"; docker pause "$OS_CONTAINER" >/dev/null || fail 'docker pause failed' ;;
        database)
            log 'Appending SHOPWARE_ES_ENABLED=0 to .env.local'
            if [ "$ENV_SAVED" = 0 ]; then
                env_save original || { shop "rm -rf '$ENV_SAVE_DIR'"; fail 'Saving .env.local failed (nothing was changed).'; }
                ENV_SAVED=1
            fi
            env_append '# mn-outage-check database mode (outage-check.sh restores this file)' 'SHOPWARE_ES_ENABLED=0' || fail 'Appending to .env.local failed.'
            env_changed || fail 'Clearing the cache or reloading PHP-FPM failed.'
            ;;
    esac
}

preconditions() {
    [ "$(docker inspect -f '{{.State.Running}}' "$SHOP" 2>/dev/null)" = true ] || fail "The shop container $SHOP is not running."
    shop "test -d '$LOCK'" || fail "The shop lock $LOCK is not held. Take it first (docker exec $SHOP mkdir $LOCK) and release it when done."
}

do_pass() {
    preconditions
    local host_sum shop_sum
    host_sum=$(shasum -a 256 "$SCRIPT_DIR/outage-check.php" | cut -d' ' -f1)
    shop_sum=$(shop "sha256sum '$PHP_SCRIPT' 2>/dev/null" | cut -d' ' -f1)
    [ "$host_sum" = "$shop_sum" ] || fail "The shop's $PHP_SCRIPT differs from this repository's: sync the plugin first (CLAUDE.md)."
    "$SCRIPT_DIR/switch.sh" status | grep -qx 'state: on' || fail 'OpenSearch is not switched on: run tests/opensearch/switch.sh on first (switch.sh status must say "state: on").'
    if shop "test -e '$WORK_DIR' || test -e '$ENV_SAVE_DIR'"; then
        fail 'An earlier outage check was interrupted: run tests/opensearch/outage-check.sh recover first.'
    fi
    shop_php check || fail 'Preconditions not met (see above).'

    mkdir -p "$OUT" || fail "Cannot create $OUT"
    local base
    base="$OUT/outage-$(date +%Y%m%d-%H%M%S)-$MODE"
    RAW="$base.ndjson"
    JSON="$base.json"
    : > "$RAW" || fail "Cannot write $RAW"
    # everything printed from here on also goes to the log on the host. A signal to the whole
    # process group must not kill tee (the next log line would hit SIGPIPE and end the script
    # before the cleanup), and a write to a dead tee must not kill the script either.
    trap '' PIPE
    exec 2> >(trap '' INT TERM HUP; exec tee -a "$base.log" >&2)
    log "Outage check, mode $MODE, max time $MAX_TIME s per request; output $base.{json,ndjson,log}"
    docker exec "$SHOP" sh -c "grep -E '^(APP_ENV|SHOPWARE_HTTP_CACHE_ENABLED)=' '$ROOT/.env' '$ROOT/.env.local' 2>/dev/null" >&2 || true

    trap cleanup EXIT
    trap 'on_signal INT' INT
    trap 'on_signal TERM' TERM
    trap 'on_signal HUP' HUP

    if [ -n "$APP_ENV_OVERRIDE" ]; then
        log "Appending APP_ENV=$APP_ENV_OVERRIDE to .env.local for this pass"
        env_save original || { shop "rm -rf '$ENV_SAVE_DIR'"; fail 'Saving .env.local failed (nothing was changed).'; }
        ENV_SAVED=1
        env_append '# mn-outage-check pass environment (outage-check.sh restores this file)' "APP_ENV=$APP_ENV_OVERRIDE" || fail 'Appending to .env.local failed.'
        env_save stage || fail 'Saving the staged .env.local failed.'
        env_changed || fail 'Clearing the cache or reloading PHP-FPM failed.'
    fi

    PREPARED=1
    shop_php prepare || fail 'prepare failed'
    shop_php sessions || fail 'sessions failed'
    run_phase before
    clear_http_cache || fail 'cache:clear:http failed'
    apply_change
    run_phase during
    # like switch.sh off: a signal must not interrupt the undo halfway
    trap '' INT TERM HUP
    undo_change || fail 'Undoing the change failed'
    trap 'on_signal INT' INT
    trap 'on_signal TERM' TERM
    trap 'on_signal HUP' HUP
    run_phase after
    # cleanup (EXIT trap): restore, cache:clear:http, summarize, switch status
}

do_recover() {
    preconditions
    log 'Recovering from an interrupted outage check'
    local failed=0
    case $(os_state) in
        paused) log "Unpausing $OS_CONTAINER"; docker unpause "$OS_CONTAINER" >/dev/null || failed=1 ;;
        exited|created) log "Starting $OS_CONTAINER"; docker start "$OS_CONTAINER" >/dev/null || failed=1 ;;
        running) ;;
        *) log "$OS_CONTAINER does not exist (switch off?)" ;;
    esac
    if [ "$(os_state)" = running ]; then
        wait_for_opensearch || failed=1
    fi
    if shop "test -d '$ENV_SAVE_DIR'"; then
        log 'Restoring .env.local'
        if env_restore original; then
            env_changed || failed=1
        else
            log "ERROR: restoring .env.local failed; check it by hand against $ENV_SAVE_DIR"
            failed=1
        fi
    fi
    if [ "$failed" = 0 ]; then
        shop_php restore || failed=1
        clear_http_cache || failed=1
    fi
    "$SCRIPT_DIR/switch.sh" status >&2 || true
    [ "$failed" = 0 ] || fail 'Recovery incomplete (see above).'
    log 'Recovered.'
}

command=${1:-}
[ $# -gt 0 ] && shift
case $command in
    healthy|stopped|paused|database)
        MODE=$command
        while [ $# -gt 0 ]; do
            case $1 in
                --out) [ $# -ge 2 ] || fail '--out needs a directory'; OUT=$2; shift 2 ;;
                --out=*) OUT=${1#--out=}; shift ;;
                --max-time=*) MAX_TIME=${1#--max-time=}; shift ;;
                --app-env=prod|--app-env=dev) APP_ENV_OVERRIDE=${1#--app-env=}; shift ;;
                *) fail "Unknown option $1" ;;
            esac
        done
        [ -n "$OUT" ] || fail '--out <host dir> is required (the raw output is kept on the Docker host).'
        echo "$MAX_TIME" | grep -Eq '^[1-9][0-9]*$' || fail '--max-time must be a positive number of seconds.'
        do_pass
        ;;
    recover)
        do_recover
        ;;
    *)
        echo 'Usage: tests/opensearch/outage-check.sh <healthy|stopped|paused|database> --out <host dir> [--max-time=<s>] [--app-env=prod|dev] | recover' >&2
        exit 2
        ;;
esac
