#!/usr/bin/env bash
# Checks what bin/setup leaves behind when it fails. It runs copies of the
# script in a temporary directory, so it needs no Docker or database and never
# touches docker/env. bin/test runs it too.
set -euo pipefail
cd "$(dirname "$0")/.."

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
REAL_OPENSSL=$(command -v openssl)
export REAL_OPENSSL

# Stands in for openssl and causes one problem, at call number PROBLEM_AT.
# bin/setup makes 6 calls for dev.env, then 8 for test.env.
mkdir "$work/fake"
cat >"$work/fake/openssl" <<'END'
#!/usr/bin/env bash
echo call >>calls
find docker/env -type f ! -perm 600 >>not-private
if [ "$(($(wc -l <calls)))" = "$PROBLEM_AT" ]; then
    case $PROBLEM in
        openssl-fails) exit 1 ;;
        short-secret) echo abc; exit ;;
        write-fails) chmod 400 docker/env/draft.* ;;
        terminated) kill -TERM "$SETUP_PID" ;;
        file-appears) echo "from another setup" >docker/env/dev.env ;;
    esac
fi
exec "$REAL_OPENSSL" "$@"
END
chmod +x "$work/fake/openssl"

new_project() {
    project=$(mktemp -d "$work/project.XXXXXX")
    mkdir "$project/bin"
    cp bin/setup "$project/bin/setup"
}

# setup <problem> <call number>
setup() {
    problem=$1 call=$2 status=0
    rm -f "$project/calls"
    output=$(
        # Every write to a file fails, as on a full disk.
        if [ "$problem" = disk-full ]; then trap '' XFSZ; ulimit -f 0; fi
        export PROBLEM=$problem PROBLEM_AT=$call PATH="$work/fake:$PATH"
        bash -c 'export SETUP_PID=$$; exec "$0"' "$project/bin/setup" 2>&1
    ) || status=$?
}

fail() {
    printf 'FAILED: %s at call %s: %s\n%s\n' "$problem" "$call" "$1" "$output" >&2
    exit 1
}

# expect_only [file...]: these files exist, private and complete, and no others.
expect_only() {
    local found file lines
    found=$(cd "$project/docker/env" && echo $(ls -A))
    [ "$found" = "$*" ] || fail "expected files '$*', found '$found'"
    [ ! -s "$project/not-private" ] || fail "readable by others: $(sort -u "$project/not-private")"
    [ -z "$(find "$project/docker/env" -type f ! -perm 600)" ] || fail "a file is not private"
    for file in "$@"; do
        [ "$file" = dev.env ] && lines=14 || lines=17
        [ "$(grep -cE '^[A-Z_]+=.+' "$project/docker/env/$file")" -eq "$lines" ] || fail "$file is incomplete"
    done
}

# A failure leaves only complete files, and running setup again finishes the job.
expect_clean_failure() {
    local before
    new_project
    setup "$1" "$2"
    [ "$status" -ne 0 ] || fail "setup reported success"
    if [ "$call" -le 6 ]; then expect_only; else expect_only dev.env; fi
    before=$(cat "$project/docker/env/dev.env" 2>/dev/null || true)

    setup none 0
    [ "$status" -eq 0 ] || fail "setup did not work after the failure"
    expect_only dev.env test.env
    [ -z "$before" ] || [ "$before" = "$(cat "$project/docker/env/dev.env")" ] || fail "dev.env was overwritten"
}

# Every case has its own copy, so eight run at a time.
pids= failed=no
wait_for_cases() {
    local pid
    for pid in $pids; do wait "$pid" || failed=yes; done
    pids=
}
start_case() {
    expect_clean_failure "$@" &
    pids="$pids $!"
    [ "$(echo $pids | wc -w)" -lt 8 ] || wait_for_cases
}

for number in $(seq 14); do
    start_case openssl-fails "$number"
    start_case short-secret "$number"
done
# Calls 1 and 7 happen before there is a draft to write to.
for number in 2 6 8 14; do
    start_case write-fails "$number"
    start_case terminated "$number"
done
start_case disk-full 0
wait_for_cases
[ "$failed" = no ] || exit 1
echo "failed setup leaves no partial file: OK"

new_project
mkdir -p "$project/docker/env"
echo "my own dev" >"$project/docker/env/dev.env"
echo "my own test" >"$project/docker/env/test.env"
setup none 0
[ "$status" -eq 0 ] || fail "setup failed"
[ "$(cat "$project/docker/env/dev.env" "$project/docker/env/test.env")" = $'my own dev\nmy own test' ] || fail "an existing file was overwritten"

new_project
setup file-appears 6
[ "$status" -eq 0 ] || fail "setup failed"
[ "$(cat "$project/docker/env/dev.env")" = "from another setup" ] || fail "a file created in the meantime was overwritten"
[ "$(cd "$project/docker/env" && echo $(ls -A))" = "dev.env test.env" ] || fail "a draft was left behind"
echo "existing files are never overwritten: OK"
