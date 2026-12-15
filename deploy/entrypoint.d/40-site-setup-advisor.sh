#!/bin/sh
# Opens or closes the site-setup-advisor module's addresses (GET /api/v1/site-setup-advisor
# and below; deploy/site-setup-advisor/controllers/SetupController.php) and installs
# the module the image carries (copied by deploy/Dockerfile.humhub).
#
# The stack's env file holds SITE_SETUP_ADVISOR_TOKEN_SHA256, the SHA-256 of the
# token and never the token, so the token exists only with whoever uses it.
# The hash is stored as the module's tokenHash setting; with no hash, or one
# that is not 64 hex digits, the setting is removed and the addresses refuse
# everyone. The token is settled first and every failure closes: if the
# setting cannot be written or removed, the module's folder is deleted, which
# needs no database, so an earlier token cannot stay valid behind a failed
# start. Nothing here stops the site.
SRC=/usr/local/share/humhub-site-setup-advisor
cd /var/www/localhost/htdocs/protected
[ -d "$SRC" ] || exit 0
closed() { rm -rf modules/site-setup-advisor; echo "40-site-setup-advisor: $1; the module is removed and its addresses are gone" >&2; exit 0; }

if printf %s "${SITE_SETUP_ADVISOR_TOKEN_SHA256:-}" | grep -qE '^[0-9a-f]{64}$'; then
  # settings/set prints the value it stores; the hash stays out of the log.
  php yii settings/set site-setup-advisor tokenHash "$SITE_SETUP_ADVISOR_TOKEN_SHA256" > /dev/null || closed "the token's hash was not stored"
  STATE="answers the token whose hash is SITE_SETUP_ADVISOR_TOKEN_SHA256"
else
  php yii settings/delete site-setup-advisor tokenHash > /dev/null || closed "the token's hash was not removed"
  [ -z "${SITE_SETUP_ADVISOR_TOKEN_SHA256:-}" ] && STATE="refuses everyone: no SITE_SETUP_ADVISOR_TOKEN_SHA256" \
    || STATE="refuses everyone: SITE_SETUP_ADVISOR_TOKEN_SHA256 is not 64 hex digits"
fi

# Copied only when the image carries another version than the folder holds,
# and then the cache is flushed: HumHub caches every module's config.php,
# and a new address would not exist until the cache went. Copied beside and
# moved into place, so a half-copied module is never loaded.
if ! diff -rq "$SRC" modules/site-setup-advisor > /dev/null 2>&1; then
  rm -rf modules/site-setup-advisor modules/.site-setup-advisor.new
  # The entrypoint runs as root and the web application as nginx; the module
  # test runs this as nginx, which cannot chown.
  cp -r "$SRC" modules/.site-setup-advisor.new \
    && { [ "$(id -u)" != 0 ] || chown -R -h nginx:nginx modules/.site-setup-advisor.new; } \
    && mv modules/.site-setup-advisor.new modules/site-setup-advisor \
    && php yii cache/flush-all > /dev/null \
    || closed "the module was not installed"
fi
php yii module/enable site-setup-advisor > /dev/null || closed "the module was not enabled"
echo "40-site-setup-advisor: /api/v1/site-setup-advisor $STATE"
exit 0
