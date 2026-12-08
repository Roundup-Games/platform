<?php

use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| scripts/test-gate.sh
|--------------------------------------------------------------------------
|
| Every slice from M086/S02 closes with a regression block of parallel
| Pest lines. The parallel suite shares one ephemeral Testcontainers
| Postgres, and under load a worker's first connection occasionally fails
| with SQLSTATE[08006] ("received invalid response to SSL negotiation") —
| green on a rerun (KNOWLEDGE L255, L406), but red as a bare gate line with
| nobody attending to do that rerun. The wrapper reruns its command once,
| and only, on that signature; CI's clean-runner job stays the real gate.
|
| The wrapper also keeps the time (2026-12-07): a command still running at
| TEST_GATE_TIMEOUT is stopped with everything it started, and the status is
| 124 — the code `timeout` uses. A test waiting on something that never
| comes otherwise runs until somebody notices; one ran for nine hours.
|
| The script is driven through Symfony Process with `bash -c` snippets that
| count their own runs into a state file — no network, no database. Each
| case names the environment variable that carries its state-file path,
| and everything a case writes lives under a per-case prefix that the
| afterEach sweeps.
*/

/**
 * Run scripts/test-gate.sh from the repo root and wait for it to finish.
 *
 * @param  array<int, string>  $argv  the wrapper's arguments: the command it runs, then that command's own arguments
 * @param  array<string, string>  $env  variables for the wrapper and the command it runs
 */
function runTestGate(array $argv, array $env = [], ?string $input = null): Process
{
    $process = new Process(['bash', 'scripts/test-gate.sh', ...$argv], base_path(), $env, $input, 30);
    $process->run();

    return $process;
}

/**
 * A `bash -c` body that records one run, then does what $body says. The
 * count lands in the state file named by $stateVar and stays in $n, so
 * $body can tell the first run from the rerun.
 */
function countedRun(string $stateVar, string $body): string
{
    return 'n=$(cat "$'.$stateVar.'" 2>/dev/null || echo 0); n=$((n + 1)); echo "$n" > "$'.$stateVar.'"; '.$body;
}

/**
 * How many times the wrapper ran the command that counts into $stateFile.
 */
function testGateRuns(string $stateFile): int
{
    $count = @file_get_contents($stateFile);

    return $count === false ? 0 : (int) $count;
}

/**
 * The failure exactly as a parallel worker prints it (KNOWLEDGE L392).
 */
function testGateFlakeText(): string
{
    return 'PDOException: SQLSTATE[08006] [7] connection to server at "localhost" (::1), port 54321 failed: received invalid response to SSL negotiation';
}

/**
 * Remove a case's scratch file or directory (one level deep — the capture
 * directory only ever holds the wrapper's own temp file).
 */
function removeTestGateScratch(string $path): void
{
    if (is_dir($path)) {
        foreach (glob($path.'/*') ?: [] as $entry) {
            @unlink($entry);
        }
        @rmdir($path);
    } else {
        @unlink($path);
    }
}

beforeEach(function () {
    // The worker pid keeps --parallel siblings from sweeping each other's files.
    $this->gateScratch = sys_get_temp_dir().'/test-gate-'.getmypid().'-'.Str::random(8);
});

afterEach(function () {
    foreach (glob($this->gateScratch.'*') ?: [] as $path) {
        removeTestGateScratch($path);
    }
});

it('runs a passing command once, echoes its output and exits 0', function () {
    $stateFile = $this->gateScratch.'.runs';

    $process = runTestGate(
        ['bash', '-c', countedRun('TEST_GATE_RUNS_PASS', 'echo "first line"; echo "second line" >&2')],
        ['TEST_GATE_RUNS_PASS' => $stateFile],
    );

    expect($process->getExitCode())->toBe(0);
    expect(testGateRuns($stateFile))->toBe(1);
    expect($process->getOutput())->toBe("first line\nsecond line\n");
    expect($process->getErrorOutput())->toBe('');
});

it('stops a command that outlives the wall clock, once, and says so', function () {
    $stateFile = $this->gateScratch.'.runs';

    $process = runTestGate(
        ['bash', '-c', countedRun('TEST_GATE_RUNS_HANGS', 'echo "started"; sleep 20')],
        ['TEST_GATE_RUNS_HANGS' => $stateFile, 'TEST_GATE_TIMEOUT' => '1'],
    );

    expect($process->getExitCode())->toBe(124);
    expect(testGateRuns($stateFile))->toBe(1);
    expect($process->getOutput())->toBe("started\n");
    expect($process->getErrorOutput())->toContain('stopped after 1 s');
    expect($process->getErrorOutput())->not->toContain('rerunning once');
});

it('never reruns a run the wall clock stopped, even when its output carries the flake', function () {
    $stateFile = $this->gateScratch.'.runs';

    $process = runTestGate(
        ['bash', '-c', countedRun('TEST_GATE_RUNS_HANGS_FLAKE', 'echo "'.testGateFlakeText().'"; sleep 20')],
        ['TEST_GATE_RUNS_HANGS_FLAKE' => $stateFile, 'TEST_GATE_TIMEOUT' => '1'],
    );

    expect($process->getExitCode())->toBe(124);
    expect(testGateRuns($stateFile))->toBe(1);
    expect($process->getErrorOutput())->not->toContain('rerunning once');
});

it('never reruns a failure that is not the connection flake and exits with its own status', function (string $stateVar, string $body, int $exit) {
    $stateFile = $this->gateScratch.'.runs';

    $process = runTestGate(['bash', '-c', countedRun($stateVar, $body)], [$stateVar => $stateFile]);

    expect($process->getExitCode())->toBe($exit);
    expect(testGateRuns($stateFile))->toBe(1);
    expect($process->getErrorOutput())->not->toContain('rerunning once');
})->with([
    'assertion failure' => ['TEST_GATE_RUNS_ASSERTION', 'echo "FAILED  it lists nearby games"; exit 1', 1],
    'DDL deadlock between parallel workers' => ['TEST_GATE_RUNS_DEADLOCK', 'echo "PDOException: SQLSTATE[40P01]: deadlock detected"; exit 1', 1],
    'any other exit status' => ['TEST_GATE_RUNS_OTHER', 'exit 3', 3],
]);

it('reruns once and exits 0 when only the first run hits the connection flake', function () {
    $stateVar = 'TEST_GATE_RUNS_FLAKE_ONCE';
    $stateFile = $this->gateScratch.'.runs';
    $body = 'if [[ $n -eq 1 ]]; then echo "$TEST_GATE_FLAKE_TEXT"; exit 1; fi; echo "green on the rerun"';

    $process = runTestGate(['bash', '-c', countedRun($stateVar, $body)], [
        $stateVar => $stateFile,
        'TEST_GATE_FLAKE_TEXT' => testGateFlakeText(),
    ]);

    expect($process->getExitCode())->toBe(0);
    expect(testGateRuns($stateFile))->toBe(2);
    expect($process->getOutput())->toContain(testGateFlakeText(), 'green on the rerun');
    expect($process->getErrorOutput())->toContain('rerunning once');
});

it('exits with the rerun status after exactly two runs when the flake persists', function () {
    $stateVar = 'TEST_GATE_RUNS_FLAKE_TWICE';
    $stateFile = $this->gateScratch.'.runs';

    $process = runTestGate(['bash', '-c', countedRun($stateVar, 'echo "$TEST_GATE_FLAKE_TEXT"; exit 1')], [
        $stateVar => $stateFile,
        'TEST_GATE_FLAKE_TEXT' => testGateFlakeText(),
    ]);

    expect($process->getExitCode())->toBe(1);
    expect(testGateRuns($stateFile))->toBe(2);
    expect(substr_count($process->getOutput(), 'SQLSTATE[08006]'))->toBe(2);
});

it('does not rerun a passing command whose output mentions the signature', function () {
    $stateVar = 'TEST_GATE_RUNS_PASS_WITH_SIGNATURE';
    $stateFile = $this->gateScratch.'.runs';

    $process = runTestGate(['bash', '-c', countedRun($stateVar, 'echo "$TEST_GATE_FLAKE_TEXT"; exit 0')], [
        $stateVar => $stateFile,
        'TEST_GATE_FLAKE_TEXT' => testGateFlakeText(),
    ]);

    expect($process->getExitCode())->toBe(0);
    expect(testGateRuns($stateFile))->toBe(1);
    expect($process->getErrorOutput())->toBe('');
});

it('does not rerun a command that a signal killed', function () {
    $stateVar = 'TEST_GATE_RUNS_KILLED';
    $stateFile = $this->gateScratch.'.runs';

    $process = runTestGate(['bash', '-c', countedRun($stateVar, 'echo "$TEST_GATE_FLAKE_TEXT"; kill -TERM $$')], [
        $stateVar => $stateFile,
        'TEST_GATE_FLAKE_TEXT' => testGateFlakeText(),
    ]);

    expect($process->getExitCode())->toBe(143);
    expect(testGateRuns($stateFile))->toBe(1);
    expect($process->getErrorOutput())->not->toContain('rerunning once');
});

it('passes arguments through unchanged', function () {
    $process = runTestGate(['printf', '[%s]', 'two words', '$HOME', '*']);

    expect($process->getExitCode())->toBe(0);
    expect($process->getOutput())->toBe('[two words][$HOME][*]');
});

it('gives the command no stdin', function () {
    $process = runTestGate(
        ['bash', '-c', 'if read -r line; then echo "read: $line"; exit 9; fi; echo "stdin closed"'],
        input: "typed into the gate\n",
    );

    expect($process->getExitCode())->toBe(0);
    expect($process->getOutput())->toBe("stdin closed\n");
});

it('prints usage and exits 2 when no command is given', function () {
    $process = runTestGate([]);

    expect($process->getExitCode())->toBe(2);
    expect($process->getErrorOutput())->toContain('usage: bash scripts/test-gate.sh <command> [args...]');
});

it('removes its capture file on the way out', function (string $body, int $runs) {
    $stateFile = $this->gateScratch.'.runs';
    $captureDir = $this->gateScratch.'.tmp';
    mkdir($captureDir);

    $process = runTestGate(['bash', '-c', countedRun('TEST_GATE_RUNS_CAPTURE', $body)], [
        'TEST_GATE_RUNS_CAPTURE' => $stateFile,
        'TEST_GATE_FLAKE_TEXT' => testGateFlakeText(),
        // Trailing slash on purpose: TMPDIR commonly carries one.
        'TMPDIR' => $captureDir.'/',
    ]);

    expect($process->getExitCode())->toBe(0);
    expect(testGateRuns($stateFile))->toBe($runs);
    expect(is_dir($captureDir))->toBeTrue();
    expect(glob($captureDir.'/*'))->toBe([]);
})->with([
    'after a passing run' => ['echo done', 1],
    'after a rerun' => ['if [[ $n -eq 1 ]]; then echo "$TEST_GATE_FLAKE_TEXT"; exit 1; fi; echo done', 2],
]);
