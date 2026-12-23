#!/bin/sh
# Files the app writes (storage/, raw activity data included) are not readable by other host accounts:
# group-readable for the repo's group, nothing for others. Then the image's usual entrypoint.
umask 027
exec docker-php-entrypoint "$@"
