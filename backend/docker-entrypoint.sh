#!/bin/sh
set -e
# Idempotently create the admin account from env, then start Apache.
php /var/www/html/bin/seed.php || echo "seed skipped/failed"
exec apache2-foreground
