#!/bin/bash
# The one launcher of the live secret sweep (#1214, docs/specs/SECRET_GUARD.md "Sweep speed").
# Every start of the sweep goes through this file. It runs the sweep at the lowest CPU priority
# (nice 19) and in the idle I/O class (ionice -c3), so the sweep never competes with a person's work.
# Usage: secret-guard-sweep.sh [path-to-secret-guard.php]
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
sweeper="${1:-${AICLI_SECRET_GUARD_SWEEPER:-$here/secret-guard.php}}"
prefix=()
command -v nice >/dev/null 2>&1 && prefix+=(nice -n 19)
command -v ionice >/dev/null 2>&1 && prefix+=(ionice -c3)
exec "${prefix[@]}" php -d display_errors=0 "$sweeper" sweep
