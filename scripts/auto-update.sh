#!/usr/bin/env bash
#
# Bring the demo up to date with the repository on GitHub: when the branch
# has new commits, fast-forward this checkout and run deploy.sh. Meant for
# cron, e.g. every 10 minutes:
#
#   */10 * * * * /bin/bash $HOME/rads-ojsdemo/scripts/auto-update.sh $HOME/ojsdemo_new --journal=nj --seed --snapshot >> $HOME/logs/ojs-auto-update.log 2>&1
#
#   scripts/auto-update.sh /path/to/ojs [deploy.sh options…]
#
# Options of its own (before or after the deploy options):
#   --branch=NAME   remote branch to follow (default: claude/ojs-demo-setup-zsrlh7)
#   --force         run deploy.sh even when there is nothing new
#
# It never discards anything: when this checkout has local commits or edits
# that are not on GitHub, it logs that and does nothing (push them first).
# It waits for a running demo reset (same lock as demo-reset.sh), so the two
# never work on the site at the same time. Prints nothing when up to date.
#
# shellcheck source=lib/common.sh
source "$(dirname "$0")/lib/common.sh"

BRANCH="claude/ojs-demo-setup-zsrlh7"; FORCE=0; ARGS=()
for arg in "$@"; do
	case "$arg" in
		--branch=*) BRANCH="${arg#*=}" ;;
		--force) FORCE=1 ;;
		-h|--help) sed -n '2,19p' "$0"; exit 0 ;;
		*) ARGS+=("$arg") ;;
	esac
done
[ "${#ARGS[@]}" -gt 0 ] || die "Usage: scripts/auto-update.sh /path/to/ojs [deploy.sh options…]"
OJS_ARG="${ARGS[0]}"
DEPLOY_ARGS=("${ARGS[@]:1}")
stamp() { date '+%Y-%m-%d %H:%M:%S'; }

cd "$REPO_DIR" || die "cannot enter $REPO_DIR"

# One run at a time, and never during a demo reset
SNAP="$HOME/ojs-demo-snapshot"
mkdir -p "$SNAP"
exec 9>"$SNAP/.reset.lock"
if command -v flock >/dev/null 2>&1; then
	flock -w 900 9 || { echo "$(stamp) another update or reset is still running, skipped"; exit 0; }
fi

if ! git fetch --quiet origin "$BRANCH" 2>"$SNAP/.fetch.err"; then
	echo "$(stamp) git fetch failed: $(tr '\n' ' ' < "$SNAP/.fetch.err")"
	exit 1
fi
LOCAL="$(git rev-parse HEAD)"
REMOTE="$(git rev-parse FETCH_HEAD)"
# the last revision deploy.sh finished; a failed deploy is retried next time
DEPLOYED_FILE="$SNAP/.deployed-revision"
DEPLOYED="$(cat "$DEPLOYED_FILE" 2>/dev/null || true)"

if [ "$LOCAL" = "$REMOTE" ] && [ "$FORCE" != 1 ] && { [ -z "$DEPLOYED" ] || [ "$DEPLOYED" = "$LOCAL" ]; }; then
	exit 0
fi

if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
	echo "$(stamp) not updating: files of the checkout were edited on the server:"
	git status --short --untracked-files=no | sed 's/^/    /'
	echo "    commit and push them to GitHub (or undo them), then it updates again"
	exit 1
fi
if [ "$LOCAL" != "$REMOTE" ] && ! git merge-base --is-ancestor "$LOCAL" "$REMOTE"; then
	echo "$(stamp) not updating: this checkout has commits that are not on GitHub ($BRANCH):"
	git log --oneline "$REMOTE..$LOCAL" | sed 's/^/    /'
	echo "    push them: git push origin HEAD:$BRANCH"
	exit 1
fi

echo
if [ "$LOCAL" != "$REMOTE" ]; then
	echo "===== $(stamp) update $(git rev-parse --short "$LOCAL") → $(git rev-parse --short "$REMOTE")"
	git log --oneline "$LOCAL..$REMOTE" | sed 's/^/    /'
	git merge --ff-only --quiet "$REMOTE" || { echo "$(stamp) fast-forward failed"; exit 1; }
else
	echo "===== $(stamp) deploy $(git rev-parse --short "$LOCAL") again (the last deploy did not finish)"
fi

# deploy.sh from the new revision; its own lock-free steps run under our lock
if NO_COLOR=1 bash "$REPO_DIR/scripts/deploy.sh" "$OJS_ARG" "${DEPLOY_ARGS[@]}"; then
	git rev-parse HEAD > "$DEPLOYED_FILE"
	echo "===== $(stamp) done"
else
	echo "===== $(stamp) deploy.sh FAILED (exit $?) — the code is updated, the site may be half-deployed; see above"
	exit 1
fi
