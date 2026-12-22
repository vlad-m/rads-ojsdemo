#!/usr/bin/env bash
#
# Restore the demo installation from the snapshot made by demo-snapshot.sh:
# database, uploaded files and public files; then clear caches. Intended for
# cron, e.g. every 3 hours:
#
#   0 */3 * * * /bin/bash $HOME/rads-ojsdemo/scripts/demo-reset.sh $HOME/ojsdemo_new >> $HOME/logs/ojs-demo-reset.log 2>&1
#
#   scripts/demo-reset.sh /path/to/ojs [SNAPSHOT_DIR]
#
# shellcheck source=lib/common.sh
source "$(dirname "$0")/lib/common.sh"

require_ojs "${1:-}"
SNAP="${2:-$HOME/ojs-demo-snapshot}"
for f in files.tar.gz public.tar.gz; do
	[ -s "$SNAP/$f" ] || die "Snapshot file missing: $SNAP/$f (run demo-snapshot.sh first)"
done
[ -s "$SNAP/db.pgdata.gz" ] || [ -s "$SNAP/db.sql.gz" ] || die "Database snapshot missing in $SNAP (run demo-snapshot.sh first)"
FILES_DIR="$(files_dir)"
RESTORED=""
[ -n "$FILES_DIR" ] && [ "$FILES_DIR" != "/" ] && [ -d "$FILES_DIR" ] || die "Invalid files_dir: $FILES_DIR"

# One reset at a time. auto-update.sh takes the same lock, often in the same
# minute, so wait for it instead of skipping the reset.
exec 9>"$SNAP/.reset.lock"
if command -v flock >/dev/null 2>&1; then
	flock -w 900 9 || die "Another reset or update is still running, skipped."
fi

TMP="$(mktemp -d "$SNAP/.tmp.XXXXXX")"
trap 'rm -rf "$TMP"' EXIT
db_prepare "$TMP"
SNAP_ENGINE="$(sed -n 's/^db_engine=//p' "$SNAP/snapshot.info" 2>/dev/null)"
[ -z "$SNAP_ENGINE" ] || [ "$SNAP_ENGINE" = "$DB_ENGINE" ] || die "Snapshot was taken from $SNAP_ENGINE, the site uses $DB_ENGINE."

step "$(date '+%Y-%m-%d %H:%M:%S') reset from $SNAP ($(sed -n 's/^date=//p' "$SNAP/snapshot.info" 2>/dev/null))"

if [ -s "$SNAP/db.pgdata.gz" ]; then
	# PostgreSQL data snapshot (PHP/PDO): empty the tables and load the rows
	RESTORED="$("$PHP" "$REPO_DIR/scripts/lib/pg-data.php" restore "$OJS_DIR" "$SNAP/db.pgdata.gz")" || die "database restore failed"
	run_sql() { "$PHP" "$REPO_DIR/scripts/lib/pg-data.php" exec "$OJS_DIR" "$1"; }
else
	# SQL dump: drop every table (also ones created after the snapshot), then load
	db_drop_all
	gzip -dc "$SNAP/db.sql.gz" | "${DB_CLI[@]}" >/dev/null
	run_sql() { db_sql "$1"; }
fi
# Keep open review requests "fresh" so the demo reviewer never sees them overdue
if [ "$DB_ENGINE" = mysql ]; then
	SHIFT="date_assigned = NOW() - INTERVAL 3 DAY, date_notified = NOW() - INTERVAL 3 DAY, date_response_due = NOW() + INTERVAL 4 DAY, date_due = NOW() + INTERVAL 25 DAY"
else
	SHIFT="date_assigned = NOW() - INTERVAL '3 days', date_notified = NOW() - INTERVAL '3 days', date_response_due = NOW() + INTERVAL '4 days', date_due = NOW() + INTERVAL '25 days'"
fi
run_sql "UPDATE review_assignments SET $SHIFT WHERE date_confirmed IS NULL AND date_completed IS NULL AND declined = 0 AND cancelled = 0" >/dev/null || true
ok "$(date +%H:%M:%S) database restored${RESTORED:+ ($RESTORED)}"

# Files: extract next to the live directory, then swap
restore_dir() { # ARCHIVE TARGET_DIR [KEEP_FILE...]
	local archive="$1" target="$2"; shift 2
	local parent new old keep
	parent="$(dirname "$target")"
	new="$(mktemp -d "$parent/.demo-new.XXXXXX")"
	old="$parent/.demo-old.$$"
	tar -xzf "$archive" -C "$new"
	for keep in "$@"; do
		if [ -e "$target/$keep" ]; then
			mkdir -p "$new/$(dirname "$keep")"
			cp -p "$target/$keep" "$new/$keep"
		fi
	done
	chmod --reference="$target" "$new" 2>/dev/null || chmod 755 "$new"
	mv "$target" "$old"
	mv "$new" "$target"
	rm -rf "$old"
}
restore_dir "$SNAP/files.tar.gz" "$FILES_DIR" .htaccess usageStats/IPGeoDB.mmdb
ok "$(date +%H:%M:%S) files_dir restored"
restore_dir "$SNAP/public.tar.gz" "$OJS_DIR/public" .htaccess index.html
ok "$(date +%H:%M:%S) public/ restored"

clear_cache
ok "$(date +%H:%M:%S) caches cleared"
