#!/bin/sh
set -eu

php bin/migrate.php
exec docker-php-entrypoint "$@"
