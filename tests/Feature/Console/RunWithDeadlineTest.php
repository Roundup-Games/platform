<?php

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
