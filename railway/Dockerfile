# syntax=docker/dockerfile:1
# NSP Indexer for Railway: nginx in front of php-fpm, run as www-data, with
# only the code the indexer needs to run copied in (see also
# railway/Dockerfile.dockerignore, which keeps the rest out of the build).
#
# Build it from the repository's root:
#   docker build -f railway/Dockerfile -t nspindexer-railway .
#
# The image is pinned by tag and by the digest of its amd64 build. Change
# both together.
FROM php:8.6.1-fpm-alpine@sha256:16ae0ab4787a02eded7aaaff2d8d77ced9a44b7d78b37e313ac81c275d4653d2

RUN apk add --no-cache nginx

# Everything the indexer uses is already in the image. Stop the build, not
# the deployment, if a later image drops one of them.
RUN for ext in curl openssl SimpleXML hash json; do \
        php -m | grep -qix "$ext" || { echo "missing PHP extension: $ext"; exit 1; }; \
    done

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && rm -f /usr/local/etc/php-fpm.d/*.conf
COPY railway/php/php.ini /usr/local/etc/php/conf.d/99-nspindexer.ini
COPY railway/php/php-fpm.conf /usr/local/etc/php-fpm.conf
COPY railway/nginx.conf /etc/nginx/nginx.conf.template
COPY railway/php.conf /etc/nginx/php.conf
COPY --chmod=755 railway/entrypoint.sh /usr/local/bin/entrypoint.sh

# The application: the two scripts nginx may run, the page and its assets,
# the libraries they load and the token tool. Owned by root, so the running
# application cannot change its own code.
WORKDIR /app
COPY index.php netinstall.php page.html VERSION ./
COPY lib ./lib
COPY css ./css
COPY js ./js
COPY img ./img
COPY tools/token.php ./tools/token.php
COPY railway/env ./.env

# The only places the running user may write: nginx's working files, and
# /run/nspindexer and /tmp/nspindexer for the rendered configuration, the
# token records and the cache. /srv/games is where a library on a volume
# would be mounted; it is empty and unused with a bucket.
RUN mkdir -p /run/nspindexer /tmp/nspindexer /srv/games /var/lib/nginx/tmp /var/log/nginx \
    && chown -R www-data:www-data /run/nspindexer /tmp/nspindexer /var/lib/nginx /var/log/nginx

# Defaults. Each can be replaced by a Railway variable of the same name; the
# bucket, its keys and TOKENS_JSON have no default (see railway/README.md).
# Net install is off: the indexer cannot reach a console at home from here.
ENV GAME_DIR="/srv/games" \
    CACHE_DIR="/tmp/nspindexer/cache" \
    TOKENS_FILE="/run/nspindexer/tokens.json" \
    ALLOWED_EXTENSIONS="nsp,xci,nsz,xcz" \
    ENABLE_NET_INSTALL="false" \
    NET_INSTALL_SRC="false" \
    CONSOLE_IP_ADDRESS="" \
    REGEX_TITLEID="0100[0-9A-F]{12}" \
    REGEX_TITLEID_BASE="0100[0-9A-F]{8}[02468ACE]000" \
    REGEX_TITLEID_UPDATE="0100[0-9A-F]{9}800" \
    PHP_MEMORY_LIMIT="1024M"

USER www-data
EXPOSE 8080
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
