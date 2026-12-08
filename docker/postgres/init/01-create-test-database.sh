#!/bin/sh
# Runs once, when the postgres volume is first initialised.
# Creates the separate database used by the PHPUnit integration tests.
set -e

if [ -n "$DB_TEST_DATABASE" ]; then
    psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
        -c "CREATE DATABASE \"$DB_TEST_DATABASE\" OWNER \"$POSTGRES_USER\";"
fi
