#!/bin/sh
# Prepares ~/svn/aicom/trunk from plugin/ — the only folder that ships. It never commits: SVN needs an explicit go.
set -e
cd "$(dirname "$0")"
TRUNK="${1:-$HOME/svn/aicom/trunk}"
fail() { echo "STOP: $1" >&2; exit 1; }

[ -z "$(git status --porcelain)" ] || fail "uncommitted changes"

# Only what is listed here may ship.
for f in $(ls -A plugin); do
    case "$f" in
        admin|assets|includes|languages|modules|aicom.php|readme.txt|uninstall.php) ;;
        *) fail "plugin/$f is not on the list of what ships" ;;
    esac
done
stray=$(find plugin -name '.*' -o -name '*.md' -o -name '*.log' -o -name 'test-*' -o -name '*.zip')
[ -z "$stray" ] || fail "stray files: $stray"

# Every PHP file refuses direct access.
open=$(find plugin -name '*.php' -exec grep -LE "defined\( *'(ABSPATH|WP_UNINSTALL_PLUGIN)' *\)" {} +) || true
[ -z "$open" ] || fail "can be opened from the web: $open"

V=$(sed -n "s/^define( 'AICOM_VERSION', '\(.*\)' );/\1/p" plugin/aicom.php)
grep -q "^ \* Version: *$V\$" plugin/aicom.php || fail "the header's version is not $V"
grep -q "^Stable tag: $V\$" plugin/readme.txt || fail "the stable tag is not $V"
grep -q "^= $V =\$" plugin/readme.txt || fail "no changelog for $V"

docker run --rm -v "$PWD/plugin":/p:ro php:7.4-cli sh -c \
    'find /p -name "*.php" | xargs -n1 -P4 php -l >/tmp/l 2>&1 || { grep -v "^No syntax" /tmp/l; exit 1; }' || fail "PHP 7.4"

rsync -a --delete plugin/ "$TRUNK/"
echo "$V is in $TRUNK. Next: svn status, svn add/rm, and svn commit only when asked."
