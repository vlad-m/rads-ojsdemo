#!/usr/bin/env bash
#
# Run the OJS task scheduler (required by OJS 3.5) with the right PHP and
# OJS directory. For cron, every minute:
#
#   * * * * * /bin/bash $HOME/rads-ojsdemo/scripts/ojs-scheduler.sh $HOME/ojsdemo_new >/dev/null 2>&1
#
# shellcheck source=lib/common.sh
source "$(dirname "$0")/lib/common.sh"
require_ojs "${1:-}" >/dev/null
cd "$OJS_DIR" && exec "$PHP" lib/pkp/tools/scheduler.php run
