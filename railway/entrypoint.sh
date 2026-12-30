#!/bin/sh
# Starts the indexer: writes the access tokens and the nginx configuration
# from the service's variables, then runs php-fpm and nginx. The container
# stops when either of them does, so that Railway restarts it.
set -eu

PORT="${PORT:-8080}"
RUN=/run/nspindexer

# What is written below is for this user only.
umask 077
mkdir -p "$CACHE_DIR" "$(dirname "$TOKENS_FILE")"

# TOKENS_JSON holds the token records (hashes, not the tokens) made by
# tools/token.php. Without any, the application serves nothing and says so.
if [ -n "${TOKENS_JSON:-}" ]; then
    printf '%s\n' "$TOKENS_JSON" > "$TOKENS_FILE"
fi
unset TOKENS_JSON
# A damaged set of records stops the start, so that a deployment with a
# mistake in TOKENS_JSON fails and the one before it stays in service.
php -r '
    require "/app/lib/Auth.php";
    try {
        $keys = Auth::readKeys(getenv("TOKENS_FILE"));
    } catch (Exception $e) {
        fwrite(STDERR, "nspindexer: TOKENS_JSON is not what tools/token.php writes: " . $e->getMessage() . "\n");
        exit(1);
    }
    $active = 0;
    foreach ($keys as $key) {
        if (empty($key["revoked"])) {
            $active++;
        }
    }
    fwrite(STDERR, $active > 0
        ? "nspindexer: " . $active . " access token(s) in use\n"
        : "nspindexer: no access token is set, nothing will be served until TOKENS_JSON has one\n");
'

# The application answers with an error page while a required setting is
# missing. Say which here, where the administrator looks first.
php -r '
    require "/app/lib/Setup.php";
    $missing = (new Setup("/app/.env"))->missing();
    if ($missing) {
        fwrite(STDERR, "nspindexer: cannot run, missing required settings: " . implode(", ", $missing) . "\n");
    }
'

sed "s|\${PORT}|${PORT}|g" /etc/nginx/nginx.conf.template > "$RUN/nginx.conf"

/usr/local/sbin/php-fpm --nodaemonize &
fpm=$!
nginx -c "$RUN/nginx.conf" -g 'daemon off;' &
web=$!

stop() {
    kill -QUIT "$fpm" "$web" 2>/dev/null || true
}
trap stop TERM INT QUIT

while kill -0 "$fpm" 2>/dev/null && kill -0 "$web" 2>/dev/null; do
    sleep 1 &
    wait $! || true
done
stop
wait
exit 1
