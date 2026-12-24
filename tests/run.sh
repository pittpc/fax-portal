#!/bin/bash
#
# Runs the portal's tests:   bash tests/run.sh                 all of them
#                            bash tests/run.sh junk outbox     only these
#                            bash tests/run.sh --list          what there is
#
# Nothing real is touched. It makes a copy of the portal in a work folder, with its own config.php, its own database
# (made, and dropped at the end), a stand-in for Skyetel, and a mail server that only keeps what it gets.
# See tests/README.md for what has to be installed.

set -u
cd "$(dirname "$0")" && TESTS=$PWD && REPO=$(dirname "$TESTS")

# In this order; basics and passwords also run first when only some are asked for
FIRST=(basics passwords)
SUITES=(lists email_alerts menus keep_for filters pick_dates send_again settings_page dashboard fax_machines help debug_page mark_all
    not_printed carrier_name machine_alerts two_step everyday passkeys impersonate roles encryption providers code_boxes
    records junk outbox nextcloud notifications backup look bootstrap activity links medical new_install)

export FAX_TEST_DB=${FAX_TEST_DB:-fax_portal_tests}
export FAX_TEST_MYSQL=${FAX_TEST_MYSQL:-mysql -uroot}      # how to get into MariaDB as someone who may make databases
DB_HOST=${FAX_TEST_DB_HOST:-localhost}                     # where the portal finds it
WORK=${FAX_TEST_WORK:-/tmp/fax-portal-tests}
export FAX_TEST_NEXTCLOUD=${FAX_TEST_NEXTCLOUD:-}          # a folder made by tests/nextcloud.sh
export TZ=America/New_York PYTHONDONTWRITEBYTECODE=1 PYTHONPATH=$TESTS

stop() { echo "$*" >&2; exit 2; }

case "${1:-}" in
    --list) for s in "${FIRST[@]}" "${SUITES[@]}"; do printf '%-16s %s\n' "$s" "$(sed -n '1s/"""//gp' "suites/$s.py")"; done; exit ;;
    -*) sed -n '3,10s/^# \{0,1\}//p' run.sh; exit 2 ;;
esac
CHOSEN=()
for s in "$@"; do
    [ -f "suites/$s.py" ] || stop "There's no suite called $s. See: bash tests/run.sh --list"
    [[ " ${FIRST[*]} " == *" $s "* ]] || CHOSEN+=("$s")
done
[ $# -eq 0 ] && CHOSEN=("${SUITES[@]}")

# ---------------------------------------------------------------- can it run here?

[[ $FAX_TEST_DB =~ ^[a-z0-9_]+_tests$ ]] || stop "FAX_TEST_DB has to end in _tests: that database is dropped and made again."
[ -e "$WORK" ] && [ ! -e "$WORK/.fax-portal-tests" ] && stop "$WORK exists and isn't from an earlier run. Set FAX_TEST_WORK to a folder that can be emptied."
missing=()
for c in php mysql mysqldump qpdf pdftotext pdftoppm soffice curl openssl setsid python3; do command -v $c >/dev/null || missing+=("$c"); done
python3 -c 'import playwright, requests, aiosmtpd, cryptography, pyotp, http_ece, PIL' 2>/dev/null || missing+=("Python packages (pip install -r tests/requirements.txt)")
[ ${#missing[@]} -eq 0 ] || stop "Missing: $(IFS=,; echo "${missing[*]}" | sed 's/,/, /g'). See tests/README.md."
$FAX_TEST_MYSQL -e 'SELECT 1' >/dev/null 2>&1 || stop "Can't get into the database with: $FAX_TEST_MYSQL   (set FAX_TEST_MYSQL)"
if [ -z "${FAX_TEST_CHROME:-}" ]; then
    FAX_TEST_CHROME=$(command -v google-chrome || command -v chromium || command -v chromium-browser || true)   # or else Playwright's own
fi
export FAX_TEST_CHROME
for port in 18080 18090 18025 18096; do
    (exec 3<>/dev/tcp/127.0.0.1/$port) 2>/dev/null && stop "Something is already using port $port. Is another run still going?"
done

# ---------------------------------------------------------------- set up

started=()
finish() {
    for pid in "${started[@]}"; do kill -- "-$pid" 2>/dev/null; done
    $FAX_TEST_MYSQL -e "DROP DATABASE IF EXISTS $FAX_TEST_DB; DROP USER IF EXISTS 'fax_tests'@'localhost', 'fax_tests'@'%'" 2>/dev/null
}
trap finish EXIT
trap 'exit 130' INT TERM

serve() { # name, command...
    local name=$1; shift
    setsid "$@" >"$WORK/logs/$name.log" 2>&1 &
    started+=($!)
}
wait_for() { # port
    for _ in $(seq 50); do (exec 3<>/dev/tcp/127.0.0.1/"$1") 2>/dev/null && return; sleep 0.2; done
    stop "Nothing came up on port $1. See $WORK/logs."
}

rm -rf "$WORK"; mkdir -p "$WORK"/{logs,shots,tmp,acme,skyetel/files,sessions,cert,php,start,app}
touch "$WORK/.fax-portal-tests"
cp -r files "$WORK/files"
cp -r "$REPO"/{bin,cron,lib,public,sql,src,config.sample.php,index.php,CHANGELOG.md} "$WORK/app/"
mkdir -p "$WORK"/app/storage/{faxes,tmp}
export FAX_TEST_APP=$WORK/app

pass=$(openssl rand -hex 12)
sed "s/@PASS@/$pass/; s/@HOST@/$DB_HOST/; s/@DB@/$FAX_TEST_DB/" settings.php >"$WORK/app/config.php"
$FAX_TEST_MYSQL 2>&1 <<SQL | grep -v 'Using a password' >&2
DROP DATABASE IF EXISTS $FAX_TEST_DB;
CREATE DATABASE $FAX_TEST_DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
DROP USER IF EXISTS 'fax_tests'@'localhost', 'fax_tests'@'%';
CREATE USER 'fax_tests'@'localhost' IDENTIFIED BY '$pass';
CREATE USER 'fax_tests'@'%' IDENTIFIED BY '$pass';
GRANT ALL ON $FAX_TEST_DB.* TO 'fax_tests'@'localhost';
GRANT ALL ON $FAX_TEST_DB.* TO 'fax_tests'@'%';
SQL
$FAX_TEST_MYSQL "$FAX_TEST_DB" <"$REPO/sql/schema.sql" 2>/dev/null || stop "sql/schema.sql couldn't be loaded."
cd "$WORK" || exit 2
printf 'AdminPass123!\n' | php app/bin/create_admin.php admin@msp.test Johnny >/dev/null || stop "The first admin couldn't be made."

# The stand-in push service speaks https, so PHP has to trust its certificate too
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=localhost -addext subjectAltName=DNS:localhost -keyout cert/key.pem -out cert/cert.pem 2>/dev/null
printf 'curl.cainfo=%s\nsession.save_path=%s\n' "$WORK/cert/cert.pem" "$WORK/sessions" >php/tests.ini
export PHP_INI_SCAN_DIR=:$WORK/php

MOCK_DIR=$WORK/skyetel serve skyetel php -S 127.0.0.1:18090 "$TESTS/mock_skyetel.php"
PHP_CLI_SERVER_WORKERS=4 serve web php -S 127.0.0.1:18080 -t "$WORK/app/public"
serve mail python3 -m aiosmtpd -n -l 127.0.0.1:18025 -c aiosmtpd.handlers.Mailbox "$WORK/mail"
[ -n "$FAX_TEST_NEXTCLOUD" ] && PHP_CLI_SERVER_WORKERS=2 serve nextcloud php -S 127.0.0.1:18099 -t "$FAX_TEST_NEXTCLOUD" && wait_for 18099
wait_for 18090; wait_for 18080; wait_for 18025

# ---------------------------------------------------------------- run

failed=()
run() {
    local suite=$1 from=$SECONDS
    printf '%-16s ' "$suite"
    if timeout 1200 python3 "$TESTS/suites/$suite.py" >"logs/suite_$suite.log" 2>&1; then
        echo "$(grep -oE '[0-9]+/[0-9]+ passed' "logs/suite_$suite.log" | tail -1)  ($((SECONDS - from)) s)"
        return 0
    fi
    failed+=("$suite")
    echo "FAILED  $(grep -oE '[0-9]+/[0-9]+ passed' "logs/suite_$suite.log" | tail -1)"
    grep -E '^FAIL|^SQL' "logs/suite_$suite.log" | cut -c1-400 | sed 's/^/    /'
    grep -q '^Traceback' "logs/suite_$suite.log" && tail -4 "logs/suite_$suite.log" | cut -c1-400 | sed 's/^/    /'
    return 1
}

# Each suite starts from the same point, so none depends on what another one did
dump() { ${FAX_TEST_MYSQL/mysql/mysqldump} "$FAX_TEST_DB" 2>/dev/null; }
keep_start() { dump >start/db.sql; cp -a app/storage app/config.php skyetel mail start/; }
back_to_start() {
    $FAX_TEST_MYSQL -e "DROP DATABASE $FAX_TEST_DB; CREATE DATABASE $FAX_TEST_DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" 2>/dev/null
    $FAX_TEST_MYSQL "$FAX_TEST_DB" <start/db.sql 2>/dev/null
    rm -rf app/storage skyetel mail sessions/* tmp/* acme/* app/src/providers/AcmeProvider.php
    cp -a start/storage start/config.php app/; cp -a start/skyetel start/mail .
}

echo "Work folder: $WORK"
bad=$(find app -name '*.php' -not -path '*/lib/*' -print0 | xargs -0 -n 40 -P 2 sh -c 'for f; do php -l "$f" 2>&1 | grep -v "^No syntax errors\|^$"; done' sh)
[ -z "$bad" ] || { echo "$bad"; exit 1; }
bash "$TESTS/tables.sh" "$REPO" || failed+=(tables)

for s in "${FIRST[@]}"; do run "$s" || { echo "Everything else starts from this one, so the rest wasn't run."; exit 1; }; done
[ ${#CHOSEN[@]} -gt 0 ] && keep_start
for s in "${CHOSEN[@]}"; do
    if [ "$s" = nextcloud ] && [ -z "$FAX_TEST_NEXTCLOUD" ]; then
        printf '%-16s skipped: needs a real Nextcloud, see tests/README.md\n' "$s"
        continue
    fi
    back_to_start
    run "$s"
done

warnings=$(cat logs/web.log logs/suite_*.log | grep -oE 'PHP (Fatal error|Parse error|Warning|Notice|Deprecated).*' | sort | uniq -c | head -20)
if [ -n "$warnings" ]; then
    failed+=("PHP warnings")
    echo "PHP warnings:"; echo "$warnings"
fi
echo
if [ ${#failed[@]} -gt 0 ]; then
    echo "Failed: $(IFS=,; echo "${failed[*]}" | sed 's/,/, /g'). Full output is in $WORK/logs, screenshots in $WORK/shots."
    exit 1
fi
echo "Everything passed."
