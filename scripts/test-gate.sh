#!/usr/bin/env bash
#
# test-gate.sh — run one command; rerun it ONCE, and only, on the known
# Testcontainers connection flake.
#
# Usage:
#   bash scripts/test-gate.sh <command> [args...]
#
#   APP_DEBUG=true bash scripts/test-gate.sh php artisan test --compact --parallel tests/Feature/Discovery
#
# Why (M086/S01-T05): the parallel suite shares one ephemeral Testcontainers
# Postgres, and under load a worker's first connection occasionally fails
# with SQLSTATE[08006] ("received invalid response to SSL negotiation" — a
# TCP self-connect on ::1, not a database, TLS or test defect; KNOWLEDGE
# L255 / L406). The victim is green on a rerun, but a bare gate line reports
# the flake as a failed task, and an unattended run has nobody to do that
# rerun by hand (two flakes in twelve partition runs at the base commit).
#
# Contract:
#   - The command runs with stdin from /dev/null. Its combined stdout and
#     stderr are captured to a temporary file and echoed after each run.
#   - Exit 0 passes through untouched: one run, nothing added to the output.
#   - A non-zero exit is rerun ONLY when its output carries SQLSTATE[08006]
#     — a connection failure is never an application assertion. The rerun is
#     the same command, once, and its status is final. A notice on stderr
#     marks the rerun, and the first run's output stays visible as evidence.
#   - A run that died by a signal (status 128 or above) is never rerun.
#   - A command still running at TEST_GATE_TIMEOUT seconds (5400 — an hour
#     and a half — unless set; 0 turns the clock off) is stopped with
#     everything it started, through scripts/run-with-deadline.sh, and the
#     status is 124: the code `timeout` uses for a run that ran out of
#     time. It is never rerun. Why (2026-12-07): a test waiting on
#     something that never comes otherwise runs until somebody notices —
#     one ran for nine hours. The database sessions of the tests bound
#     their own lock waits (tests/bootstrap.php); the clock is for every
#     other way of waiting.
#   - Every other failure — assertions, order dependence, DDL deadlocks
#     (SQLSTATE[40P01]), compile warnings, a command that was not found —
#     exits with the first run's status and is never retried.
#
# This is a local convenience, not a gate. CI's clean-runner job stays the
# authoritative gate: a line that passes here only after a rerun still has
# to pass there without one.
#
# No dependencies beyond bash and coreutils; the temporary file is removed
# by an EXIT trap. No `set -e`: the command's own exit status is the output
# of this script and must be inspected, not fatal.

usage() {
    printf 'usage: bash scripts/test-gate.sh <command> [args...]\n'
}

case "${1:-}" in
    '' )
        usage >&2
        exit 2
        ;;
    -h | --help )
        usage
        exit 0
        ;;
    -- )
        shift
        ;;
esac

if [[ $# -eq 0 ]]; then
    usage >&2
    exit 2
fi

# The wall clock, in seconds.
deadline="${TEST_GATE_TIMEOUT:-5400}"
if [[ ! "$deadline" =~ ^[0-9]+$ ]]; then
    printf 'test-gate: TEST_GATE_TIMEOUT must be a number of seconds, not %s\n' "$deadline" >&2
    exit 2
fi
here=$(cd "$(dirname "$0")" && pwd)

# mktemp with an explicit template: BSD (macOS, bash 3.2) and GNU both take
# a path ending in X's, unlike their divergent `-t` forms.
scratch="${TMPDIR:-/tmp}"
scratch="${scratch%/}"
if ! capture=$(mktemp "${scratch}/test-gate.XXXXXXXX" 2>/dev/null); then
    printf 'test-gate: could not create a temporary file in %s\n' "$scratch" >&2
    exit 1
fi
trap 'unlink "$capture"' EXIT

# One run of the command, under the wall clock. stdin from /dev/null: a
# command that reads the terminal must not hang on, or consume, the gate's
# input.
run_once() {
    bash "$here/run-with-deadline.sh" "$deadline" "$@" </dev/null >"$capture" 2>&1
    status=$?
    cat "$capture"
}

run_once "$@"

# Exit 0 passes through untouched — even when the output mentions the
# signature: nothing failed, so there is nothing to rerun.
if [[ "$status" -eq 0 ]]; then
    exit 0
fi

# A run the wall clock stopped is not a test result, and has nothing to
# rerun: report it as it is.
if [[ "$status" -eq 124 ]]; then
    printf '\ntest-gate: stopped after %s s — the command was still running, and so was everything it started. A test is waiting on something that never comes; its last output is above. TEST_GATE_TIMEOUT sets the limit.\n\n' "$deadline" >&2
    exit 124
fi

# A signal death (128 + signal number) is an interrupted run, not a test
# result: report it as is, never start a rerun nobody asked for.
if [[ "$status" -lt 128 ]] && grep -qF 'SQLSTATE[08006]' "$capture"; then
    printf '\ntest-gate: first run hit the SQLSTATE[08006] connection flake — rerunning once; the rerun status is final.\n\n' >&2
    run_once "$@"
fi

exit "$status"
