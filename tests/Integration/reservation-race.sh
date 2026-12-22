#!/usr/bin/env bash
# Start a disposable, socket-only InnoDB instance. Never read project DB credentials.
set -euo pipefail
cd "$(dirname "$0")/../.."
PHP_BIN="${PHP_BIN:-php83}"
engine="${1:-sqlite}"
if [ "$engine" = mariadb ]; then
    for program in mariadbd mariadb-install-db mariadb mariadb-admin; do command -v "$program" >/dev/null; done
fi
command -v "$PHP_BIN" >/dev/null
scratch=$(mktemp -d /tmp/biblos-reservation.XXXXXX)
socket="$scratch/test.sock"
cleanup() {
    if [ -n "${server:-}" ]; then
        mariadb-admin --no-defaults --socket="$socket" -uroot shutdown >/dev/null 2>&1 || kill "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
    fi
    rm -rf -- "$scratch"
}
trap cleanup EXIT
if [ "$engine" = mariadb ]; then
    mariadb-install-db --no-defaults --datadir="$scratch/data" --auth-root-authentication-method=normal >"$scratch/install.log" 2>&1 || { cat "$scratch/install.log"; exit 1; }
    mariadbd --no-defaults --datadir="$scratch/data" --socket="$socket" --pid-file="$scratch/test.pid" \
        --skip-networking --skip-log-bin --innodb-buffer-pool-size=32M --log-error="$scratch/errors.log" &
    server=$!
    for i in {1..100}; do
        if ! kill -0 "$server" 2>/dev/null; then cat "$scratch/errors.log"; exit 1; fi
        if [ -S "$socket" ] && mariadb-admin --no-defaults -uroot --socket="$socket" ping >/dev/null 2>&1; then break; fi
        sleep 0.1
    done
    test -S "$socket" || { cat "$scratch/errors.log"; exit 1; }
    mariadb --no-defaults -uroot --socket="$socket" -e 'CREATE DATABASE reservation_race'
elif [ "$engine" = sqlite ]; then
    socket="$scratch/test.sqlite"
    touch "$socket"
else
    echo 'Choose sqlite or mariadb' >&2
    exit 1
fi
export APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: MAIL_MAILER=array CACHE_DRIVER=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
worker() {
    "$PHP_BIN" tests/Integration/reservation-race.php "$socket" "$@"
}
worker setup
for channel in web ios; do
    if [ "$channel" = web ]; then second=ios; else second=web; fi
    worker "$channel" first &
    winner=$!
    for i in {1..150}; do
        if [ -f "$socket.locked" ]; then break; fi
        sleep 0.05
    done
    test -f "$socket.locked"
    worker "$second" second
    wait "$winner"
    worker verify "$channel"
    rm -f "$socket.locked" "$socket.waiting"
done
