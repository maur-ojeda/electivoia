#!/bin/sh
set -e

# Apply pending Doctrine migrations before serving. Deploys used to skip this, and
# production ran code that expected a column the database did not have.
# If a migration fails, "set -e" stops the container before the server starts, so
# the new task never becomes healthy. --all-or-nothing rolls back the whole batch.
# Only for the server command: one-off runs (shell, console) must not migrate.
if [ "$1" = "frankenphp" ]; then
    php /app/bin/console doctrine:migrations:migrate \
        --env=prod --no-debug --no-interaction \
        --all-or-nothing --allow-no-migration
fi

# Warm the Symfony prod cache at startup, when DATABASE_URL is available.
# The Docker build warms most of the cache, but some warmers (e.g. EasyAdmin)
# need a real DB connection that isn't present at build time.
php /app/bin/console cache:warmup --env=prod --no-debug 2>&1 || true

exec "$@"
