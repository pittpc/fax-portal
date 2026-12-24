#!/bin/bash
# Do the numbered updates in sql/updates/ end up with the same tables as sql/schema.sql? Starts from the oldest
# schema.sql in the git history, so it needs the whole history. Called by run.sh.
repo=$1; db=$FAX_TEST_DB
printf '%-16s ' tables
first=$(git -C "$repo" log --format=%H -- sql/schema.sql 2>/dev/null | tail -1)
if [ -z "$first" ]; then
    echo "skipped: needs the repo's git history"
    exit 0
fi
version() { grep -oE "'schema_version', '[0-9]+'" | grep -oE '[0-9]+'; }
fresh() { $FAX_TEST_MYSQL -e "DROP DATABASE $db; CREATE DATABASE $db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" 2>/dev/null; }
# Columns and keys in a fixed order: an update may add a column somewhere else than schema.sql lists it
tables() {
    ${FAX_TEST_MYSQL/mysql/mysqldump} --no-data --skip-comments "$db" 2>/dev/null | sed -E 's/ AUTO_INCREMENT=[0-9]+//; s/,$//' \
        | awk '/^CREATE TABLE/{t=$3} /^  /{print t, $0}  /^\) ENGINE/{print t, $0}' | sort
}
tables >tmp/tables_new.txt
$FAX_TEST_MYSQL "$db" -N -e "SELECT 1" >/dev/null 2>&1
${FAX_TEST_MYSQL/mysql/mysqldump} "$db" 2>/dev/null >tmp/tables_keep.sql

old=$(git -C "$repo" show "$first:sql/schema.sql" | version)
fresh; git -C "$repo" show "$first:sql/schema.sql" | $FAX_TEST_MYSQL "$db" 2>/dev/null
out=$(php app/bin/update_db.php 2>&1); code=$?
tables >tmp/tables_updated.txt
now=$($FAX_TEST_MYSQL -N "$db" -e "SELECT setting_value FROM settings WHERE setting_key = 'schema_version'" 2>/dev/null)
fresh; $FAX_TEST_MYSQL "$db" <tmp/tables_keep.sql 2>/dev/null

latest=$(version <"$repo/sql/schema.sql")
if [ $code -eq 0 ] && [ "$now" = "$latest" ] && diff tmp/tables_new.txt tmp/tables_updated.txt >tmp/tables.diff; then
    echo "updates $((old + 1)) to $latest give the same tables as a new install"
    exit 0
fi
echo "FAILED  updating from $old stopped at ${now:-nothing}, or the tables differ from sql/schema.sql ($latest):"
{ [ $code -eq 0 ] || echo "$out"; head -20 tmp/tables.diff; } | sed 's/^/    /'
exit 1
