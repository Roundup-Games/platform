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
#   - Stopped itself, by a harness's timeout or a Ctrl-C, it passes the stop
#     on: the command and everything it started are stopped, and the status
#     is 128 plus the signal's number, as for a command ended by a signal.
#     Neither the run nor the alarm ever outlives this script: a run left
#     alone has no clock over it, and an alarm left alone holds everything
#     its parent held for the rest of the limit.
#
# How: job control gives the command a process group of its own, so a
# parallel test run (a runner and its workers) is stopped as one unit with
# a single signal to the group. An alarm process counts the limit in
# one-second ticks and, if the run is still alive, sends TERM to the group —
# and KILL three seconds later to what ignored it — then leaves a mark. The
# ticks are what let an alarm whose script was killed outright notice that
# it is alone. The run itself is awaited without polling, so a short run
# gains no latency. A run still alive at the limit is reported as cut
# short, whatever it goes on to return. A command that moves itself or its
# children into another process group or session escapes the stop: nothing
# in the test tooling does that.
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
# no stray process behind when the run ends first. It ticks rather than
# sleeping the whole limit, because being killed outright is the one stop no
# trap below can answer: an alarm whose wrapper is gone has nothing left to
# guard for, and notices within a tick ($$ is the wrapper's pid here too).
set -m
(
    waited=0

    while (( waited < limit )); do
        kill -0 "$$" 2>/dev/null || exit 1
        sleep 1
        waited=$((waited + 1))
    done

    kill -0 "$run" 2>/dev/null || exit 1
    echo fired > "$marker"
    kill -TERM -- "-$run" 2>/dev/null
    sleep 3
    kill -KILL -- "-$run" 2>/dev/null
) &
alarm=$!
set +m

# Stopped from outside — a harness's timeout, a Ctrl-C — the run stops with the
# wrapper, and the alarm with it. Left alone, each outlived it: the run with
# no clock over it, the alarm for the whole limit holding everything its
# parent held (2026-12-13: two ninety-minute alarms held the database claims
# of finished runs, so those runs' containers were never pruned). A trapped
# signal also wakes the wait below, which reports the run as ended by it.
stop_the_run() {
    kill -- "-$alarm" 2>/dev/null
    kill -"$1" -- "-$run" 2>/dev/null

    for ((i = 0; i < 30; i++)); do
        kill -0 "$run" 2>/dev/null || break
        sleep 0.1
    done

    kill -KILL -- "-$run" 2>/dev/null
}

trap 'stop_the_run TERM' TERM
trap 'stop_the_run INT' INT
trap 'stop_the_run HUP' HUP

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
