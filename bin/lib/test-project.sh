# Shared by bin/test and bin/negative-controls, which source it.

for tool in docker git openssl patch; do
    command -v "$tool" >/dev/null || { echo "missing required command: $tool" >&2; exit 1; }
done

lock=receipts/.running

# Two runs at once would pause each other's replicas.
start_run() {
    export ORDERFLOW_RUN_ID="$1-$(date -u +%Y%m%dT%H%M%SZ)-$(openssl rand -hex 3)"
    receipts="receipts/$ORDERFLOW_RUN_ID"
    mkdir -p "$receipts"

    if ! mkdir "$lock" 2>/dev/null && kill -0 "$(cat "$lock/pid" 2>/dev/null)" 2>/dev/null; then
        echo "another test run (process $(cat "$lock/pid")) is using the orderflow-test project" >&2
        exit 75
    fi
    echo $$ >"$lock/pid"
    trap finish_run EXIT

    echo "Run $ORDERFLOW_RUN_ID"
    {
        git log -1 --format='commit %H%n%s'
        git status --short | sed 's/^/uncommitted: /'
    } >"$receipts/source.txt"
}

build_images() {
    bin/stack test build -q migrate tests >"$receipts/build.log" 2>&1 || { cat "$receipts/build.log" >&2; exit 1; }
    docker image inspect --format '{{index .RepoTags 0}} {{.Id}}' orderflow-test-app:local orderflow-test-tests:local >>"$receipts/source.txt"
}

in_tests() { bin/stack test run --rm --no-deps -T --user "$(id -u):$(id -g)" "$@"; }

replicas_ok() { bin/stack test exec -T app php artisan orderflow:replication-status >/dev/null 2>&1; }

# Undo everything a test may have left behind: a frozen container, a stopped
# container, or a stopped SQL thread.
restore_replicas() {
    local replica
    for replica in db-replica-1 db-replica-2; do
        bin/stack test unpause "$replica" >/dev/null 2>&1 || true
        bin/stack test start "$replica" >/dev/null 2>&1 || true
        for _ in $(seq 20); do
            bin/stack test exec -T "$replica" sh -c 'exec mariadb -uroot -p"$MARIADB_ROOT_PASSWORD" -e "START REPLICA"' >/dev/null 2>&1 && break
            sleep 1
        done
    done
    # Ask the servers, not Docker: its health state lags behind after an unpause.
    for _ in $(seq 30); do
        replicas_ok && return 0
        sleep 1
    done
    return 1
}

# Runs on every exit. Cleanup problems turn success into failure, but never
# replace an earlier failure.
finish_run() {
    local status=$?
    trap - EXIT
    if declare -F restore_app >/dev/null && ! restore_app; then
        echo "CLEANUP FAILED: the API may still run patched code. Fix: bin/stack test up -d --no-deps --force-recreate app web" >&2
        [ "$status" -ne 0 ] || status=1
    fi
    if ! replicas_ok && ! restore_replicas; then
        echo "CLEANUP FAILED: the replicas are not healthy. See: bin/stack test ps" >&2
        [ "$status" -ne 0 ] || status=1
    fi
    rm -rf "$lock"
    exit "$status"
}
