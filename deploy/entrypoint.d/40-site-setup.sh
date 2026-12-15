#!/bin/sh
# Installs the site-setup module the image carries (deploy/site-setup, copied
# by deploy/Dockerfile.humhub) into the modules folder, enables it and stores
# the SHA-256 of SITE_SETUP_TOKEN as the module's tokenHash setting. The
# module answers GET /api/v1/site-setup and below to whoever presents that token; see
# deploy/site-setup/controllers/SetupController.php. Without a token in the
# stack's env file the hash is removed and the address refuses everyone. A
# failure here leaves the address closed and does not stop the site.
SRC=/usr/local/share/humhub-site-setup
cd /var/www/localhost/htdocs/protected
[ -d "$SRC" ] || exit 0
# Copied only when the image carries another version than the folder holds,
# and then the cache is flushed: HumHub caches every module's config.php,
# and a new address would not exist until the cache went.
if ! diff -rq "$SRC" modules/site-setup > /dev/null 2>&1; then
  rm -rf modules/site-setup
  # The entrypoint runs as root and the web application as nginx; the module
  # test runs this as nginx, which cannot chown.
  cp -r "$SRC" modules/site-setup && { [ "$(id -u)" != 0 ] || chown -R nginx:nginx modules/site-setup; } \
    && php yii cache/flush-all > /dev/null \
    || { echo "40-site-setup: the module was not installed" >&2; exit 0; }
fi
php yii module/enable site-setup > /dev/null \
  || { echo "40-site-setup: the module was not enabled" >&2; exit 0; }
if [ -n "${SITE_SETUP_TOKEN:-}" ]; then
  # settings/set prints the value it stores; the hash stays out of the log.
  php yii settings/set site-setup tokenHash "$(printf %s "$SITE_SETUP_TOKEN" | sha256sum | cut -d' ' -f1)" > /dev/null \
    && echo "40-site-setup: /api/v1/site-setup answers the token in SITE_SETUP_TOKEN" \
    || echo "40-site-setup: the token was not stored" >&2
else
  php yii settings/delete site-setup tokenHash > /dev/null 2>&1
  echo "40-site-setup: no SITE_SETUP_TOKEN, /api/v1/site-setup refuses everyone"
fi
exit 0
