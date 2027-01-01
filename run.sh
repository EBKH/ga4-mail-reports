#!/bin/sh
# cPanel can expose a different PHP version on the CLI than on the website.
set -eu
base=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd -P)
for php in /usr/local/bin/php /usr/bin/php /opt/cpanel/ea-php85/root/usr/bin/php /opt/cpanel/ea-php84/root/usr/bin/php /opt/cpanel/ea-php83/root/usr/bin/php /opt/cpanel/ea-php82/root/usr/bin/php /opt/cpanel/ea-php81/root/usr/bin/php /opt/homebrew/bin/php; do
    if [ -x "$php" ] && "$php" -r 'exit(PHP_SAPI === "cli" && PHP_VERSION_ID >= 80100 && !array_diff(["pdo_sqlite","curl","openssl","mbstring"],get_loaded_extensions()) ? 0 : 1);' 2>/dev/null; then
        exec "$php" "$base/report.php" "$@"
    fi
done
echo 'GA4 Mail Reports requiere PHP CLI 8.1+, curl, openssl, mbstring y pdo_sqlite.' >&2
exit 1
