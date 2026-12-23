#!/usr/bin/env bash
# Upigram end-to-end tests: installs a fresh copy in a temp folder, then runs tests/cases.php.
# Needs PHP 7.3+ with pdo_sqlite and curl. Usage: bash tests/run.sh
set -euo pipefail
REPO="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"
SITE_PORT="${SITE_PORT:-18990}"; TG_PORT="${TG_PORT:-18991}"
cleanup() { kill "${PIDS[@]}" 2>/dev/null || true; rm -rf "$TMP"; }
PIDS=(); trap cleanup EXIT

mkdir -p "$TMP/site/upigram"
cp -R "$REPO"/. "$TMP/site/upigram/"
rm -rf "$TMP/site/upigram/.git" "$TMP/site/upigram/app/config.php"
export FAKE_TG_LOG="$TMP/tg.log"

php -S "127.0.0.1:$TG_PORT" "$REPO/tests/fake-telegram.php" >/dev/null 2>&1 & PIDS+=($!)
PHP_CLI_SERVER_WORKERS=4 php -S "127.0.0.1:$SITE_PORT" -t "$TMP/site" >/dev/null 2>&1 & PIDS+=($!)
for i in $(seq 1 50); do curl -s -o /dev/null "http://127.0.0.1:$SITE_PORT/" && break; sleep 0.1; done

BASE="http://127.0.0.1:$SITE_PORT/upigram"
JAR="$TMP/cookies"
echo "Install"
PAGE="$(curl -s -c "$JAR" -b "$JAR" "$BASE/install.php")"
CSRF="$(printf '%s' "$PAGE" | sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' | head -1)"
[ -n "$CSRF" ] || { echo "  FAIL  installer page did not load"; exit 1; }
curl -s -o /dev/null -c "$JAR" -b "$JAR" --data-urlencode "csrf=$CSRF" --data-urlencode "brand=Test Shop" \
  --data-urlencode "username=admin" --data-urlencode "password=test-pass-123" --data-urlencode "password2=test-pass-123" "$BASE/install.php"
[ -f "$TMP/site/upigram/app/config.php" ] && echo "  ok    installer wrote the config" || { echo "  FAIL  install did not finish"; exit 1; }
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
[ "$(code "$BASE/install.php")" != "500" ] && echo "  ok    installer page still loads (locked)"
[ "$(code -X POST -d '{}' "$BASE/webhook.php")" = "403" ] && echo "  ok    webhook without the secret is refused" || { echo "  FAIL  webhook secret"; exit 1; }
[ "$(code -X POST -H 'X-Telegram-Bot-Api-Secret-Token: wrong' -d '{}' "$BASE/webhook.php")" = "403" ] && echo "  ok    webhook with a wrong secret is refused" || { echo "  FAIL  webhook wrong secret"; exit 1; }
[ "$(code "$BASE/cron.php")" = "403" ] && echo "  ok    cron URL without the key is refused" || { echo "  FAIL  cron key"; exit 1; }
[ "$(code "$BASE/pipe.php")" = "404" ] && echo "  ok    pipe.php is closed to the web" || { echo "  FAIL  pipe"; exit 1; }
L="$(curl -s -o /dev/null -w '%{redirect_url}' "$BASE/admin/")"
case "$L" in *login.php*) echo "  ok    admin panel asks to log in";; *) echo "  FAIL  admin not protected ($L)"; exit 1;; esac

php "$REPO/tests/cases.php" "$TMP/site/upigram" "http://127.0.0.1:$TG_PORT" || exit 1

echo "Admin panel"
AJ="$TMP/admin-cookies"
LP="$(curl -s -c "$AJ" -b "$AJ" "$BASE/admin/login.php")"
LC="$(printf '%s' "$LP" | sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' | head -1)"
curl -s -o /dev/null -c "$AJ" -b "$AJ" --data-urlencode "csrf=$LC" --data-urlencode "username=admin" --data-urlencode "password=test-pass-123" "$BASE/admin/login.php"
FAILS=0
for p in index orders withdrawals users accounts mails settings logs; do
  OUT="$(curl -s -w '\n%{http_code}' -c "$AJ" -b "$AJ" "$BASE/admin/$p.php")"
  C="${OUT##*$'\n'}"
  if [ "$C" = "200" ] && printf '%s' "$OUT" | grep -q '</html>' && ! printf '%s' "$OUT" | grep -qiE 'fatal error|warning:|notice:|deprecated:'; then echo "  ok    $p.php opens"; else echo "  FAIL  $p.php ($C)"; FAILS=$((FAILS+1)); fi
done
SP="$(curl -s -c "$AJ" -b "$AJ" "$BASE/admin/settings.php")"
SC="$(printf '%s' "$SP" | sed -n 's/.*name="csrf" value="\([a-f0-9]*\)".*/\1/p' | head -1)"
printf '%s' "$SP" | grep -q 'name="preset"' && echo "  ok    mail format picker is shown" || { echo "  FAIL  no mail format picker"; FAILS=$((FAILS+1)); }
curl -s -o /dev/null -c "$AJ" -b "$AJ" --data-urlencode "csrf=$SC" --data-urlencode "section=mail" --data-urlencode "allowed_senders=gmail.com" --data-urlencode "trusted_authserv=mx.google.com" --data-urlencode "require_auth=1" --data-urlencode "imap_lookback_hours=48" "$BASE/admin/settings.php"
php -r 'require $argv[1]."/app/bootstrap.php"; exit(setting("allowed_senders") === "famapp.in, fampay.in" ? 0 : 1);' "$TMP/site/upigram" && echo "  ok    gmail.com can't be saved as a trusted sender" || { echo "  FAIL  gmail.com was saved"; FAILS=$((FAILS+1)); }
curl -s -o /dev/null -c "$AJ" -b "$AJ" --data-urlencode "csrf=$SC" --data-urlencode "section=preset" --data-urlencode "preset=famapp" "$BASE/admin/settings.php"
php -r 'require $argv[1]."/app/bootstrap.php"; exit(setting("mail_preset") === "famapp" ? 0 : 1);' "$TMP/site/upigram" && echo "  ok    loading a mail format works" || { echo "  FAIL  preset load"; FAILS=$((FAILS+1)); }
[ "$(code -X POST --data-urlencode "section=preset" --data-urlencode "preset=famapp" -b "$AJ" "$BASE/admin/settings.php")" = "400" ] && echo "  ok    settings POST without CSRF token is refused" || { echo "  FAIL  CSRF"; FAILS=$((FAILS+1)); }
[ "$FAILS" = 0 ] || exit 1
echo "All tests passed"
