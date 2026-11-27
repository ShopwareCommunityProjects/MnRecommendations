#!/usr/bin/env bash
# Switches the shared dockware test shop to OpenSearch and back (FEAT-0009). Runs on the Docker
# host, talks to the shop container through `docker exec`. See tests/opensearch/README.md.
#
#   tests/opensearch/switch.sh on [--throw=0|1] [--no-refresh]
#   tests/opensearch/switch.sh off
#   tests/opensearch/switch.sh status
#
# on      needs the shop lock (/tmp/mn-shop-lock in the shop container, taken by the caller).
#         Saves .env.local and the switch's config file inside the shop (var/mn-opensearch-switch),
#         starts the OpenSearch container (compose.yml), appends the OpenSearch variables to
#         .env.local, writes config/packages/zz_mn_opensearch_test.yaml, deletes the compiled
#         containers and clears the cache, runs `es:index --no-queue` and checks the index alias.
#         --throw=0|1      SHOPWARE_ES_THROW_EXCEPTION (default 1, the throwing mode)
#         --no-refresh     no refresh_after_bulk (prod-like refresh, for performance runs)
#         Any error or signal (INT, TERM, HUP) after the originals were saved runs `off`.
#         After `kill -9`, run `off`: it restores from the saved originals.
# off     needs the lock. Restores .env.local and the config file byte for byte from the saved
#         originals as the manifest says (a SHA-256: restore and check; "absent": delete). If the
#         manifest or a saved copy is incomplete or damaged, it changes nothing and exits 1.
#         Then deletes the compiled containers, clears the cache, removes the OpenSearch container
#         and checks that the storefront answers 200. INT, TERM and HUP are ignored meanwhile.
# status  prints the state ("state: on", "state: off" or "state: inconsistent"); no lock needed.
#         "on" means a finished `on`, OpenSearch answering and the product alias present.
#
# Environment: MN_SHOP_CONTAINER (required: the name of your shop container), MN_SHOP_ROOT (/var/www/html),
# MN_OPENSEARCH_CONTAINER (mn-opensearch), MN_OPENSEARCH_VERSION (2.19.4),
# MN_SHOP_LOCK (/tmp/mn-shop-lock), MN_STOREFRONT_URL (http://localhost/, seen from the shop).
set -u -o pipefail

SCRIPT_DIR=$(cd "$(dirname "$0")" && pwd)
SHOP=${MN_SHOP_CONTAINER:-}
ROOT=${MN_SHOP_ROOT:-/var/www/html}
OS_CONTAINER=${MN_OPENSEARCH_CONTAINER:-mn-opensearch}
LOCK=${MN_SHOP_LOCK:-/tmp/mn-shop-lock}
STOREFRONT=${MN_STOREFRONT_URL:-http://localhost/}
OS_URL=http://127.0.0.1:9200
STATE_DIR="$ROOT/var/mn-opensearch-switch"
CONFIG_FILE="$ROOT/config/packages/zz_mn_opensearch_test.yaml"
ENV_FILE="$ROOT/.env.local"
BLOCK_START='# >>> mn-opensearch (tests/opensearch/switch.sh; `switch.sh off` restores this file)'
BLOCK_END='# <<< mn-opensearch'

if [ -z "$SHOP" ]; then
    echo 'MN_SHOP_CONTAINER is not set: set it to the name of your shop container, for example MN_SHOP_CONTAINER=my-shop tests/opensearch/switch.sh status' >&2
    exit 2
fi

export MN_SHOP_CONTAINER=$SHOP MN_OPENSEARCH_CONTAINER=$OS_CONTAINER

log() { printf '[%s] %s\n' "$(date +%H:%M:%S)" "$*"; }
fail() { log "ERROR: $*" >&2; exit 1; }

# a command inside the shop container, as the web server user, from the shop root
shop() { docker exec -u www-data -w "$ROOT" "$SHOP" sh -c "$1"; }
# a script from stdin inside the shop container, with arguments (no host-side quoting)
shop_script() { docker exec -i -u www-data -w "$ROOT" "$SHOP" sh -s -- "$@"; }

# Saves .env.local and the config file into a new state directory. The manifest (sha256: one line
# "<sha256|absent> <name>" per file) is written to a temporary file and moved into place last, so
# a manifest only exists once every copy is complete and verified.
save_originals() {
    shop_script "$STATE_DIR" "$ENV_FILE" "$CONFIG_FILE" "$1" <<'SH'
set -e
dir=$1; mode=$4
mkdir "$dir"
: > "$dir/sha256.tmp"
for pair in "env.local:$2" "config.yaml:$3"; do
    name=${pair%%:*}; source=${pair#*:}
    if [ -e "$source" ]; then
        cp -p "$source" "$dir/$name"
        hash=$(sha256sum "$source" | cut -d' ' -f1)
        [ "$(sha256sum "$dir/$name" | cut -d' ' -f1)" = "$hash" ]
        echo "$hash $name" >> "$dir/sha256.tmp"
    else
        echo "absent $name" >> "$dir/sha256.tmp"
    fi
done
echo "$mode" > "$dir/mode"
mv "$dir/sha256.tmp" "$dir/sha256"
SH
}

# Restores both files from the state directory. First validates everything (manifest with exactly
# one line per file, "absent" or a SHA-256, saved copies matching it) and changes nothing if that
# fails (exit 3); then restores and checks each file against the manifest.
restore_originals() {
    shop_script "$STATE_DIR" "$ENV_FILE" "$CONFIG_FILE" <<'SH'
set -e
dir=$1
problem() { echo "$*" >&2; exit 3; }
[ -f "$dir/sha256" ] || problem "no manifest $dir/sha256 (an interrupted save?)"
for name in env.local config.yaml; do
    lines=$(grep -c " $name\$" "$dir/sha256" || true)
    [ "$lines" = 1 ] || problem "manifest has $lines lines for $name"
    value=$(grep " $name\$" "$dir/sha256" | cut -d' ' -f1)
    [ -n "$value" ] || problem "manifest has an empty value for $name"
    if [ "$value" != absent ]; then
        echo "$value" | grep -Eq '^[0-9a-f]{64}$' || problem "manifest value for $name is no SHA-256"
        [ -f "$dir/$name" ] || problem "the saved copy of $name is missing"
        [ "$(sha256sum "$dir/$name" | cut -d' ' -f1)" = "$value" ] || problem "the saved copy of $name doesn't match the manifest"
    fi
done
for pair in "env.local:$2" "config.yaml:$3"; do
    name=${pair%%:*}; target=${pair#*:}
    value=$(grep " $name\$" "$dir/sha256" | cut -d' ' -f1)
    if [ "$value" = absent ]; then
        rm -f "$target"
    else
        cp -p "$dir/$name" "$target"
        [ "$(sha256sum "$target" | cut -d' ' -f1)" = "$value" ]
    fi
done
SH
}

compose() {
    if docker compose version >/dev/null 2>&1; then
        docker compose -f "$SCRIPT_DIR/compose.yml" "$@"
    elif command -v docker-compose >/dev/null 2>&1; then
        docker-compose -f "$SCRIPT_DIR/compose.yml" "$@"
    else
        fail 'Neither `docker compose` nor `docker-compose` is available.'
    fi
}

require_shop() {
    [ "$(docker inspect -f '{{.State.Running}}' "$SHOP" 2>/dev/null)" = true ] || fail "The shop container $SHOP is not running."
}

require_lock() {
    shop "test -d '$LOCK'" || fail "The shop lock $LOCK is not held. Take it first (docker exec $SHOP mkdir $LOCK) and release it when done."
}

clear_caches() {
    # LRN-0016: cache:clear doesn't rebuild the test kernel's compiled container
    shop 'rm -f var/cache/dev_*/Shopware_Core_Kernel*Container.php* var/cache/prod_*/Shopware_Core_Kernel*Container.php*' || return 1
    shop 'php bin/console cache:clear --no-interaction >/dev/null' || return 1
}

os_running() { [ "$(docker inspect -f '{{.State.Running}}' "$OS_CONTAINER" 2>/dev/null)" = true ]; }

os_get() { shop "curl -s -m 5 '$OS_URL$1'"; }

# the product alias and its document count, e.g. "sw_product sw_product_1764170000 2650"
product_alias() {
    local line alias index count
    line=$(os_get '/_cat/aliases?h=alias,index' 2>/dev/null | awk '$1 ~ /_product$/ {print $1, $2; exit}')
    [ -n "$line" ] || return 1
    alias=${line%% *}
    index=${line#* }
    count=$(os_get "/_cat/count/$alias?h=count" 2>/dev/null | tr -d '[:space:]')
    printf '%s %s %s\n' "$alias" "$index" "${count:-?}"
}

storefront_status() { shop "curl -s -o /dev/null -m 60 -w '%{http_code}' '$STOREFRONT'"; }

# ------------------------------------------------------------------------------------------- off
do_off() {
    local failed=0
    log 'Switching OpenSearch off'
    # an indexing run of an interrupted `on` (killing the local docker client doesn't stop it)
    shop "pkill -f 'bin/console es:index' >/dev/null 2>&1" && log 'Stopped a running es:index'
    if shop "test -d '$STATE_DIR'"; then
        # .env.local and the config file exactly as before `on`, decided by the manifest only
        local code=0
        restore_originals || code=$?
        if [ "$code" = 3 ]; then
            log "ERROR: the saved originals in $STATE_DIR are incomplete or damaged: nothing was changed. Check .env.local and $CONFIG_FILE by hand (the OpenSearch container keeps running)."
            return 1
        elif [ "$code" != 0 ]; then
            log 'ERROR: restoring .env.local or the config file failed; the saved originals stay in var/mn-opensearch-switch.'
            failed=1
        fi
    else
        log 'No saved originals (switch was not on, or already off).'
        if shop "grep -qF '$BLOCK_END' '$ENV_FILE' 2>/dev/null"; then
            log 'WARNING: .env.local has a switch block without saved originals; removing the block.'
            shop "sed -i '/^# >>> mn-opensearch/,/^# <<< mn-opensearch/d' '$ENV_FILE'" || failed=1
        fi
        shop "rm -f '$CONFIG_FILE'" || failed=1
    fi

    log 'Deleting the compiled containers and clearing the cache'
    clear_caches || { log 'ERROR: clearing the cache failed.'; failed=1; }

    if docker inspect "$OS_CONTAINER" >/dev/null 2>&1; then
        log "Removing the container $OS_CONTAINER"
        compose down --timeout 20 >/dev/null 2>&1 || docker rm -f "$OS_CONTAINER" >/dev/null 2>&1 || { log 'ERROR: removing the OpenSearch container failed.'; failed=1; }
    fi

    if [ "$failed" = 0 ]; then
        shop "rm -rf '$STATE_DIR'"
    fi

    local code
    code=$(storefront_status)
    log "Storefront: HTTP $code"
    [ "$code" = 200 ] || failed=1
    return $failed
}

# -------------------------------------------------------------------------------------------- on
STATE_SAVED=0
COMPLETED=0

on_exit() {
    local code=$?
    if [ "$STATE_SAVED" = 1 ] && [ "$COMPLETED" = 0 ]; then
        # a second Ctrl-C must not interrupt the restore
        trap - EXIT
        trap '' INT TERM HUP
        log "switch.sh on did not finish (exit $code): switching back off"
        do_off || log 'ERROR: the automatic `off` failed; run `switch.sh off` and `switch.sh status`.'
        exit 1
    fi
}

on_signal() {
    log "Interrupted ($1)"
    # the EXIT trap switches back off
    exit 130
}

do_on() {
    local throw=1 refresh=1 argument
    for argument in "$@"; do
        case $argument in
            --throw=0|--throw=1) throw=${argument#--throw=} ;;
            --no-refresh) refresh=0 ;;
            *) fail "Unknown option $argument (on [--throw=0|1] [--no-refresh])" ;;
        esac
    done

    if shop "test -d '$STATE_DIR'"; then
        fail 'The switch is already on, or an earlier run was interrupted: run `switch.sh off` first.'
    fi

    trap on_exit EXIT
    trap 'on_signal INT' INT
    trap 'on_signal TERM' TERM
    trap 'on_signal HUP' HUP

    log 'Saving .env.local and the config file'
    if ! save_originals "throw=$throw refresh=$refresh"; then
        # nothing was changed yet: drop the half-written state directory, so `off` can't act on it
        shop "rm -rf '$STATE_DIR'"
        fail 'Saving the originals failed (nothing was changed).'
    fi
    STATE_SAVED=1

    log "Starting $OS_CONTAINER"
    compose up -d >/dev/null || fail 'docker compose up failed.'
    local waited=0 health=''
    while [ $waited -lt 180 ]; do
        health=$(os_get '/_cluster/health' 2>/dev/null | sed -n 's/.*"status":"\([a-z]*\)".*/\1/p')
        if [ "$health" = green ] || [ "$health" = yellow ]; then
            break
        fi
        sleep 3
        waited=$((waited + 3))
    done
    [ "$health" = green ] || [ "$health" = yellow ] || fail "OpenSearch did not become ready within 180 s."
    log "OpenSearch $(os_get '/' | sed -n 's/.*"number" *: *"\([^"]*\)".*/\1/p') is up (cluster $health)"

    log 'Writing .env.local and the config file'
    shop "
        set -e
        if [ -s '$ENV_FILE' ] && [ -n \"\$(tail -c 1 '$ENV_FILE')\" ]; then echo >> '$ENV_FILE'; fi
        {
            echo '$BLOCK_START'
            echo 'SHOPWARE_ES_ENABLED=1'
            echo 'SHOPWARE_ES_INDEXING_ENABLED=1'
            echo 'OPENSEARCH_URL=$OS_URL'
            echo 'SHOPWARE_ES_THROW_EXCEPTION=$throw'
            echo '$BLOCK_END'
        } >> '$ENV_FILE'
        {
            echo '# Written by tests/opensearch/switch.sh on; removed by switch.sh off. Test shop only.'
            echo 'elasticsearch:'
            if [ '$refresh' = 1 ]; then
                echo '    # documents written by a test are searchable at once (integration runs)'
                echo '    refresh_after_bulk: true'
            fi
            echo '    index_settings:'
            echo '        number_of_shards: 1'
            echo '        number_of_replicas: 0'
        } > '$CONFIG_FILE'
    " || fail 'Writing .env.local or the config file failed.'

    log 'Deleting the compiled containers and clearing the cache'
    clear_caches || fail 'Clearing the cache failed.'

    log 'Indexing (es:index --no-queue)'
    # in the background, so a signal interrupts the wait at once
    shop 'php bin/console es:index --no-queue' &
    wait $! || fail 'es:index failed.'

    local alias
    # make the documents countable now (without refresh_after_bulk they appear within a second)
    shop "curl -s -o /dev/null -m 60 -X POST '$OS_URL/_refresh'"
    alias=$(product_alias) || fail 'No product index alias after es:index.'
    log "Index alias: ${alias% *} ($(echo "$alias" | cut -d' ' -f3) documents)"

    local code
    code=$(storefront_status)
    log "Storefront: HTTP $code"
    [ "$code" = 200 ] || fail "The storefront answers $code."

    shop "touch '$STATE_DIR/complete'" || fail 'Writing the completion marker failed.'
    COMPLETED=1
    trap - EXIT INT TERM HUP
    log "OpenSearch on (throw=$throw, refresh_after_bulk=$([ "$refresh" = 1 ] && echo true || echo false)). End the slot with: tests/opensearch/switch.sh off"
}

# ---------------------------------------------------------------------------------------- status
do_status() {
    local saved=0 complete=0 block=0 config=0 container=0 lock='free'
    shop "test -d '$STATE_DIR'" && saved=1
    shop "test -f '$STATE_DIR/complete'" && complete=1
    shop "grep -qF '$BLOCK_END' '$ENV_FILE' 2>/dev/null" && block=1
    shop "test -e '$CONFIG_FILE'" && config=1
    docker inspect "$OS_CONTAINER" >/dev/null 2>&1 && container=1
    shop "test -d '$LOCK'" && lock="held (since $(shop "stat -c %y '$LOCK'" | cut -d. -f1))"

    echo "shop lock $LOCK: $lock"
    echo "saved originals (var/mn-opensearch-switch): $([ $saved = 1 ] && echo "present, $(shop "cat '$STATE_DIR/mode'" 2>/dev/null), on $([ $complete = 1 ] && echo finished || echo 'NOT finished')" || echo absent)"
    echo ".env.local switch block: $([ $block = 1 ] && echo present || echo absent)"
    echo "config/packages/zz_mn_opensearch_test.yaml: $([ $config = 1 ] && echo present || echo absent)"
    if [ $container = 1 ]; then
        if os_running; then
            local version alias
            version=$(os_get '/' 2>/dev/null | sed -n 's/.*"number" *: *"\([^"]*\)".*/\1/p')
            echo "container $OS_CONTAINER: running, OpenSearch ${version:-not answering}"
            if alias=$(product_alias); then
                echo "product index: alias $(echo "$alias" | cut -d' ' -f1) -> $(echo "$alias" | cut -d' ' -f2), $(echo "$alias" | cut -d' ' -f3) documents"
            else
                echo 'product index: no alias'
            fi
        else
            echo "container $OS_CONTAINER: exists, not running"
        fi
    else
        echo "container $OS_CONTAINER: absent"
    fi

    if [ $saved = 0 ] && [ $block = 0 ] && [ $config = 0 ] && [ $container = 0 ]; then
        echo 'state: off'
    elif [ $complete = 1 ] && [ $block = 1 ] && [ $config = 1 ] && [ $container = 1 ] && os_running && product_alias >/dev/null; then
        echo 'state: on'
    else
        echo 'state: inconsistent (an interrupted on/off): run tests/opensearch/switch.sh off (if it refuses, the saved originals are damaged: check .env.local and the config file by hand)'
        return 1
    fi
}

# ------------------------------------------------------------------------------------------ main
command=${1:-}
[ $# -gt 0 ] && shift
case $command in
    on)
        require_shop
        require_lock
        do_on "$@"
        ;;
    off)
        [ $# -eq 0 ] || fail 'off takes no options.'
        require_shop
        require_lock
        # a Ctrl-C must not interrupt the restore halfway
        trap '' INT TERM HUP
        if do_off; then
            log 'OpenSearch off.'
            do_status
        else
            do_status
            exit 1
        fi
        ;;
    status)
        require_shop
        do_status
        ;;
    *)
        echo 'Usage: tests/opensearch/switch.sh on [--throw=0|1] [--no-refresh] | off | status' >&2
        exit 2
        ;;
esac
