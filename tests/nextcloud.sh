#!/bin/bash
#
# Gets a real Nextcloud ready for the nextcloud suite:
#   1. Download the server from https://nextcloud.com/install/ and unpack it. It must not be one you use.
#   2. bash tests/nextcloud.sh /path/to/nextcloud
#   3. FAX_TEST_NEXTCLOUD=/path/to/nextcloud bash tests/run.sh nextcloud
#
set -eu
nc=$(realpath "${1:?Which folder? Usage: bash tests/nextcloud.sh /path/to/nextcloud}")
[ -f "$nc/occ" ] || { echo "$nc has no occ, so it isn't an unpacked Nextcloud server." >&2; exit 2; }
if [ -s "$nc/config/config.php" ]; then
    echo "$nc is already set up. Use a freshly unpacked one, so nothing real is touched." >&2; exit 2
fi
occ() { php "$nc/occ" --no-interaction "$@"; }
occ maintenance:install --database sqlite --data-dir "$nc/test-data" --admin-user admin --admin-pass "$(openssl rand -hex 12)"
occ config:system:set trusted_domains 0 --value=127.0.0.1:18099
occ config:system:set overwrite.cli.url --value=http://127.0.0.1:18099
OC_PASS=$(openssl rand -hex 12) occ user:add --password-from-env --display-name='Smith Dental faxes' smithfax
occ user:auth-tokens:add --name=tests smithfax | tail -1 >"$nc/test-app-password"
echo "Ready. Run: FAX_TEST_NEXTCLOUD=$nc bash tests/run.sh nextcloud"
