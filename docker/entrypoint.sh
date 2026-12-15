#!/bin/sh
# Apply init.sql (idempotent, advisory-locked), then start the real process:
# Apache by default, or local_poller.php when docker-compose overrides the command.
set -e
php /var/www/html/shared/migrate.php
exec "$@"
