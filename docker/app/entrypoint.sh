#!/bin/sh
set -eu
if [ "${APP_ENV:-production}" = "production" ]; then
    php artisan config:cache --no-ansi
fi
skip_schema="${FLEET_SKIP_BOOT_SCHEMA_CHECK:-}"
if [ -z "$skip_schema" ] && { [ "${VERCEL:-}" = "1" ] || [ -n "${VERCEL_ENV:-}" ]; }; then
    skip_schema="true"
fi
if [ "$skip_schema" != "true" ]; then
    php artisan fleet:check-schema --no-ansi
fi
exec "$@"
