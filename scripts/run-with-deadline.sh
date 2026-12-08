#!/usr/bin/env bash
#
# run-with-deadline.sh — run one command under a wall-clock limit, and stop
# the whole run when the limit passes.
#
# Usage:
#   bash scripts/run-with-deadline.sh <seconds> <command> [args...]
#
#   bash scripts/run-with-deadline.sh 5400 vendor/bin/pest --parallel
#
# Why (2026-12-07): a test that waits on something that never comes — a lock
# a dead transaction still holds, a connection nobody answers — stops its
# runner and, under --parallel, every worker behind it, and nothing in the
# test suite or the pre-push hook ends it. One such run sat for nine hours.
# A limit turns that into a failure within minutes, with a status that says
# what happened.
#
# Contract:
#   - Exit status is the command's own, untouched. stdin, stdout and stderr
#     are the caller's to direct; this script prints nothing.
#   - When the limit passes, the command and everything it started are
#     stopped, and the status is 124 whatever the command then returned —
#     the code `timeout` uses for a run that ran out of time. A run cut
#     short is never reported as a result, not even as a clean exit.
#   - A limit of 0 or less disables it: the command then runs as it would
#     have without this script.
#
# How: job control gives the command a process group of its own, so a
# parallel test run (a runner and its workers) is stopped as one unit with
# a single signal to the group. An alarm process sleeps for the limit and,
# if the run is still alive, sends TERM to the group — and KILL three
# seconds later to what ignored it — then leaves a mark. The run itself is
# awaited without polling, so a short run gains no latency. A run still
# alive at the limit is reported as cut short, whatever it goes on to
# return. A command that moves itself or its children into another process
# group or session escapes the stop: nothing in the test tooling does that.
#
# No dependencies beyond bash (3.2 or later, so macOS's default shell) and
# coreutils. tests/Feature/Console/RunWithDeadlineTest.php holds this
# contract to each of its lines.

if [[ $# -lt 2 ]]; then
    printf 'usage: bash scripts/run-with-deadline.sh <seconds> <command> [args...]\n' >&2
    exit 2
fi

limit=$1
shift

# No limit: a plain run, exactly as if this script were not here.
if [[ "$limit" -le 0 ]]; then
    "$@"
    exit $?
fi

# mktemp with an explicit template: BSD (macOS, bash 3.2) and GNU both take
# a path ending in X's, unlike their divergent `-t` forms. The file is what
# the alarm leaves behind when it fires, and is removed on the way out.
marker=$(mktemp "${TMPDIR:-/tmp}/run-with-deadline.XXXXXXXX") || exit 1
trap 'rm -f "$marker"' EXIT

# The run gets a process group of its own.
set -m
"$@" &
run=$!
set +m

# So does the alarm: stopping the alarm takes its sleep with it, and leaves
# no stray process behind when the run ends first.
set -m
(
    sleep "$limit"
    kill -0 "$run" 2>/dev/null || exit 1
    echo fired > "$marker"
    kill -TERM -- "-$run" 2>/dev/null
    sleep 3
    kill -KILL -- "-$run" 2>/dev/null
) &
alarm=$!
set +m

# stderr is dropped around the wait: bash reports a job that died from a
# signal there, and the status below already says it.
status=0
wait "$run" 2>/dev/null || status=$?

# An alarm that has not fired never will: the run is over. Stop it, with
# its sleep. One that has fired finishes on its own within moments.
if [[ ! -s "$marker" ]] && kill -0 "$alarm" 2>/dev/null; then
    kill -- "-$alarm" 2>/dev/null
fi
wait "$alarm" 2>/dev/null

# The run was still alive at the limit, so it was cut short — whatever it
# went on to return. That is never a result.
if [[ -s "$marker" ]]; then
    exit 124
fi

exit "$status"
