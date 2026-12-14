#!/bin/sh
# Runs at every container start: prepares /data, creates or upgrades the database,
# prints the first-run setup code if no admin exists yet, then starts Apache.
set -e

if [ ! -w /data ]; then
    echo "ERROR: /data is not writable by $(id -un) (uid $(id -u))." >&2
    echo "With a bind mount, run on the host:  sudo chown -R 33:33 <your data folder>" >&2
    exit 1
fi
mkdir -p /data/sessions
# Remove sessions without a login that are over an hour old. Version 1.0.0 saved one for
# every logged-out visit and health check; signed-in phones and browsers are untouched.
find /data/sessions -type f -name 'sess_*' -mmin +60 -print0 | xargs -0 -r grep -L user_id | xargs -r rm -f
php /app/bin/migrate.php

exec "$@"
