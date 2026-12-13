<?php

use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| scripts/run-with-deadline.sh
|--------------------------------------------------------------------------
|
| The wall clock of every local test run: scripts/test-gate.sh and the
| pre-push hook run their suites through it. A test that waits on something
| that never comes stops its runner, and under --parallel every worker
| behind it, with nothing left to say why; one such run sat for nine hours
| on 2026-12-07. The wrapper stops the run at its limit and answers 124.
|
| Driven through Symfony Process, as scripts/test-gate.sh is in
| TestGateScriptTest. The processes it starts on purpose are stopped by the
| wrapper under test; anything a case writes lives under a per-case prefix
| that the afterEach sweeps.
*/

/**
 * Run scripts/run-with-deadline.sh from the repo root and wait for it.
 *
 * @param  array<int, string>  $command  the command it runs, then that command's own arguments
 * @param  array<string, string>  $env  variables for the command it runs
 * @return array{0: Process, 1: float} the finished process, and the seconds it took
 */
function runUnderDeadline(int $seconds, array $command, array $env = []): array
{
    $startedAt = microtime(true);
    $process = new Process(['bash', 'scripts/run-with-deadline.sh', (string) $seconds, ...$command], base_path(), $env, null, 40);
    $process->run();

    return [$process, microtime(true) - $startedAt];
}

/**
 * Whether a process is still running. One that has died and only waits to be
 * reaped (state Z) is not.
 */
function processStillRunning(int $pid): bool
{
    exec(sprintf('ps -o stat= -p %d 2>/dev/null', $pid), $state);

    return $state !== [] && ! str_starts_with($state[0], 'Z');
}

/**
 * The pids a case wrote to its file, if any.
 *
 * @return list<int>
 */
function pidsRecordedIn(string $file): array
{
    return array_values(array_map('intval', array_filter(explode("\n", (string) @file_get_contents($file)))));
}

beforeEach(function () {
    // The worker pid keeps --parallel siblings from sweeping each other's files.
    $this->deadlineScratch = sys_get_temp_dir().'/run-with-deadline-'.getmypid();
});

afterEach(function () {
    foreach (glob($this->deadlineScratch.'*') ?: [] as $path) {
        @unlink($path);
    }
});

it('passes the status, the output and the error output of a command through untouched', function () {
    [$process] = runUnderDeadline(30, ['bash', '-c', 'echo "standard output"; echo "standard error" >&2; exit 3']);

    expect($process->getExitCode())->toBe(3)
        ->and($process->getOutput())->toBe("standard output\n")
        ->and($process->getErrorOutput())->toBe("standard error\n");
});

it('adds no wait to a command that ends before the limit', function () {
    [$process, $seconds] = runUnderDeadline(30, ['sleep', '1']);

    expect($process->getExitCode())->toBe(0)
        ->and($seconds)->toBeLessThan(3.0);
});

it('stops a command that outlives the limit, with everything it started', function () {
    $children = $this->deadlineScratch.'.children';

    [$process, $seconds] = runUnderDeadline(1, ['bash', '-c', 'sleep 60 & echo $! > "$DEADLINE_CHILDREN"; sleep 60 & echo $! >> "$DEADLINE_CHILDREN"; wait'], ['DEADLINE_CHILDREN' => $children]);

    expect($process->getExitCode())->toBe(124)
        // The limit, then the three seconds given to what was only told to stop.
        ->and($seconds)->toBeGreaterThanOrEqual(3.5)
        ->and($seconds)->toBeLessThan(12.0);

    $started = pidsRecordedIn($children);

    // The wrapper waited three seconds after it stopped the run before it
    // returned, so what it stopped has long been reaped by whoever owns it now.
    expect($started)->toHaveCount(2)
        ->and(array_values(array_filter($started, 'processStillRunning')))->toBe([]);
});

it('stops what ignores TERM', function () {
    // A process that says so: it survives the first signal, and not the second.
    [$process, $seconds] = runUnderDeadline(1, ['perl', '-e', '$SIG{TERM} = "IGNORE"; sleep 60']);

    expect($process->getExitCode())->toBe(124)
        ->and($seconds)->toBeGreaterThanOrEqual(3.5)
        ->and($seconds)->toBeLessThan(12.0);
});

it('never reports a run it cut short as a result, not even a clean exit', function () {
    // Asked to stop, this command ends well: exit 0. It was still cut short.
    [$process] = runUnderDeadline(1, ['bash', '-c', 'trap "exit 0" TERM; sleep 60 & wait']);

    expect($process->getExitCode())->toBe(124);
});

it('runs a command plainly when the limit is 0', function () {
    [$process] = runUnderDeadline(0, ['bash', '-c', 'exit 7']);

    expect($process->getExitCode())->toBe(7);
});

it('refuses to run without a command', function () {
    $process = new Process(['bash', 'scripts/run-with-deadline.sh', '30'], base_path(), [], null, 10);
    $process->run();

    expect($process->getExitCode())->toBe(2)
        ->and($process->getErrorOutput())->toContain('usage:');
});

/*
 * Stopped from outside — a harness's timeout, a Ctrl-C — the wrapper used to
 * die alone: its run went on with no clock over it, and its alarm with it, for
 * the whole limit. An alarm that outlives its run keeps a hand on everything
 * its parent held (2026-12-13: two ninety-minute alarms held the database
 * claims of finished runs, so those runs' containers were never pruned).
 */

/**
 * Start the wrapper on a run that outlives the case, and wait until the run
 * is going. The run is marked with a token, and writes its own pid to a file.
 *
 * @return array{0: Process, 1: int} the running wrapper, and the pid of the run it started
 */
function startDeadlineRun(object $case, string $token): array
{
    $runFile = $case->deadlineScratch.'.run';
    $process = new Process(
        ['bash', 'scripts/run-with-deadline.sh', '60', 'bash', '-c', 'echo $$ > "$DEADLINE_RUN"; echo started; sleep 60', 'deadline-probe', $token],
        base_path(),
        ['DEADLINE_RUN' => $runFile],
        null,
        40,
    );
    $process->start();
    $process->waitUntil(fn (string $type, string $buffer): bool => str_contains($buffer, 'started'));

    return [$process, (int) @file_get_contents($runFile)];
}

/**
 * Processes whose command line is the wrapper's on this case's run: the
 * wrapper itself, and the alarm, which keeps the same command line.
 *
 * The pattern travels in the environment, never on a command line: a process
 * started to look for it would otherwise find itself.
 *
 * @return list<string>
 */
function deadlineProcessesCarrying(string $token): array
{
    putenv('DEADLINE_PATTERN=run-with-deadline.sh 60 bash .*deadline-probe '.$token);

    try {
        exec('pgrep -fl "$DEADLINE_PATTERN"', $found);
    } finally {
        putenv('DEADLINE_PATTERN');
    }

    return $found;
}

it('takes the run and the alarm with it when it is stopped from outside', function (int $signal, string $name) {
    $token = getmypid().'-'.Str::random(8);
    [$process, $runPid] = startDeadlineRun($this, $token);

    try {
        // To the wrapper alone, the way a harness's stop() delivers a signal.
        $process->signal($signal);
        $process->wait();

        expect($process->getExitCode())->toBe(128 + $signal, $name)
            ->and(processStillRunning($runPid))->toBeFalse('the run went on after the wrapper was '.$name)
            ->and(deadlineProcessesCarrying($token))->toBe([], 'the alarm outlived the wrapper');
    } finally {
        exec(sprintf('kill -KILL -- -%d 2>/dev/null', $runPid));
    }
})->with(['SIGTERM' => [15, 'terminated'], 'SIGINT' => [2, 'interrupted']]);

it('leaves no alarm behind when it is killed outright', function () {
    $token = getmypid().'-'.Str::random(8);
    [$process, $runPid] = startDeadlineRun($this, $token);

    try {
        // SIGKILL: the one signal no trap can answer. Nothing can stop the run
        // for the wrapper now, so the case does that itself below.
        $process->signal(9);
        $process->wait();

        // The alarm has nothing left to guard for. It notices within a tick.
        // The waiting is done by a process of its own: a case never sleeps.
        $watch = new Process(
            ['bash', '-c', 'for ((i = 0; i < 40; i++)); do pgrep -f -- "$DEADLINE_PATTERN" >/dev/null || exit 0; sleep 0.1; done; exit 1'],
            base_path(),
            ['DEADLINE_PATTERN' => 'run-with-deadline.sh 60 bash .*deadline-probe '.$token],
            null,
            20,
        );
        $watch->run();

        expect($watch->getExitCode())->toBe(0, 'the alarm outlived a wrapper that was killed outright');
    } finally {
        exec(sprintf('kill -KILL -- -%d 2>/dev/null', $runPid));
    }
});
