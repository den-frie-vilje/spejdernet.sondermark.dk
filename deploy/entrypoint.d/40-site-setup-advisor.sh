#!/bin/sh
# Opens or closes the site-setup-advisor module's addresses (GET /api/v1/site-setup-advisor
# and below; deploy/site-setup-advisor/controllers/SetupController.php) and installs
# the module the image carries (copied by deploy/Dockerfile.humhub).
#
# The stack's env file holds SITE_SETUP_ADVISOR_TOKENS: the tokens that open
# the addresses, each as name:hash, comma-separated, where the hash is the
# SHA-256 of the token and never the token, so a token exists only with
# whoever uses it, and the name says who that is. The list is stored as the
# module's tokens setting; with no list, or one that is not well formed in
# every entry, the setting is removed and the addresses refuse everyone. The
# tokens are settled first and every failure closes: if the setting cannot be
# written or removed, the module's folder is deleted, which needs no database,
# so an earlier token cannot stay valid behind a failed start. Nothing here
# stops the site.
SRC=/usr/local/share/humhub-site-setup-advisor
cd /var/www/localhost/htdocs/protected
[ -d "$SRC" ] || exit 0
closed() { rm -rf modules/site-setup-advisor; echo "40-site-setup-advisor: $1; the module is removed and its addresses are gone" >&2; exit 0; }

ENTRY='[A-Za-z0-9._-]+:[0-9a-f]{64}'
if printf %s "${SITE_SETUP_ADVISOR_TOKENS:-}" | grep -qE "^$ENTRY(,$ENTRY)*\$"; then
  # settings/set prints the value it stores; the hashes stay out of the log.
  php yii settings/set site-setup-advisor tokens "$SITE_SETUP_ADVISOR_TOKENS" > /dev/null || closed "the tokens were not stored"
  STATE="answers the tokens of: $(printf %s "$SITE_SETUP_ADVISOR_TOKENS" | tr ',' '\n' | cut -d: -f1 | tr '\n' ' ')"
else
  php yii settings/delete site-setup-advisor tokens > /dev/null || closed "the tokens were not removed"
  [ -z "${SITE_SETUP_ADVISOR_TOKENS:-}" ] && STATE="refuses everyone: no SITE_SETUP_ADVISOR_TOKENS" \
    || STATE="refuses everyone: SITE_SETUP_ADVISOR_TOKENS is not name:hash entries, comma-separated, each hash 64 hex digits"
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
