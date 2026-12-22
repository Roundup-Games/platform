<?php

use App\Console\Commands\ScheduleRunTask;
use App\Enums\ScheduledTaskRunStatus;
use App\Models\ScheduledTaskRun;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\CacheSchedulingMutex;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;

/*
 * schedule:run-task (2026-12-22): an operator's run of one scheduled task,
 * recorded like a scheduler's. A task's latest SCHEDULED run is what
 * schedule:health-check, the Scheduled Tasks page and the Queue Health tile
 * judge, and until this command only the scheduler wrote those runs: running
 * `php artisan bgg:weekly-sync` by hand after BGG had refused the scheduled
 * one repaired the data and left the gate red for a week.
 *
 * The promise is "indistinguishable from a scheduled occurrence": the
 * task's own entry from the schedule, every guard the scheduler applies at
 * that moment, and the scheduler's event sequence, so that
 * RecordScheduledTaskRun writes the row it always writes.
 */

/**
 * Claims a test made on the scheduler's mutexes; released after the test,
 * as the cache outlives it.
 *
 * @var list<Closure(): void>
 */
beforeEach(function () {
    Cache::forget('illuminate:schedule:paused');
    $this->claims = [];

    /** One entry per execution of a probe task. */
    $this->probeRuns = [];

    /**
     * A scheduled entry whose task is a closure, so the run stays inside
     * the test process and what it did is observable here.
     */
    $this->probeTask = function (string $key, ?Closure $body = null): CallbackEvent {
        return app(Schedule::class)
            ->call(function () use ($key, $body): void {
                $this->probeRuns[] = $key;

                if ($body !== null) {
                    $body();
                }
            })
            ->description($key);
    };
});

afterEach(function () {
    foreach ($this->claims as $release) {
        $release();
    }

    Cache::forget('illuminate:schedule:paused');
});

it('runs a scheduled task now and records its run as the scheduler would', function () {
    // The scheduled occurrence that failed — the shape the health gate reads.
    ScheduledTaskRun::factory()->create([
        'task_key' => 'probe:report',
        'status' => ScheduledTaskRunStatus::Failed,
        'error' => 'Background command exited with code 1.',
    ]);
    ($this->probeTask)('probe:report');

    $this->artisan(ScheduleRunTask::class, ['task' => 'probe:report'])
        ->expectsOutputToContain('[probe:report] ran in')
        ->assertSuccessful();

    expect($this->probeRuns)->toBe(['probe:report']);

    $run = ScheduledTaskRun::query()->whereTask('probe:report')->orderByDesc('started_at')->first();

    expect($run->status)->toBe(ScheduledTaskRunStatus::Completed)
        ->and($run->error)->toBeNull()
        ->and($run->runtime_ms)->toBeInt()
        ->and($run->finished_at)->not->toBeNull()
        // The gate's view: the latest run per task is now the good one.
        ->and(ScheduledTaskRun::latestPerTask()['probe:report']->status)->toBe(ScheduledTaskRunStatus::Completed);
});

it('records a failed run and exits FAILURE when the task throws', function () {
    // A task's own closure never throws as far as the runner can see: the
    // framework catches it and reports exit code 1, which the run row keeps
    // as "Foreground command exited with code 1." A before-callback is what
    // throws through Event::run(), as a process that cannot start does.
    ($this->probeTask)('probe:explodes')->before(fn () => throw new RuntimeException('boom'));

    $this->artisan(ScheduleRunTask::class, ['task' => 'probe:explodes'])
        ->expectsOutputToContain('[probe:explodes] failed: boom')
        ->assertFailed();

    $run = ScheduledTaskRun::query()->whereTask('probe:explodes')->sole();

    expect($run->status)->toBe(ScheduledTaskRunStatus::Failed)
        ->and($run->error)->toBe('boom')
        ->and($run->finished_at)->not->toBeNull();
});

it('names the near matches and exits INVALID for a key that is not scheduled', function () {
    ($this->probeTask)('probe:weekly-sync');
    ($this->probeTask)('probe:weekly-digest');

    $this->artisan(ScheduleRunTask::class, ['task' => 'probe:weekly'])
        ->expectsOutputToContain('No scheduled task has the key [probe:weekly]')
        ->expectsOutputToContain('probe:weekly-sync')
        ->expectsOutputToContain('probe:weekly-digest')
        ->assertExitCode(ScheduleRunTask::INVALID);

    $this->artisan(ScheduleRunTask::class, ['task' => 'nothing:alike'])
        ->expectsOutputToContain('No scheduled task has the key [nothing:alike]')
        ->expectsOutputToContain('schedule:list')
        ->assertExitCode(ScheduleRunTask::INVALID);

    expect($this->probeRuns)->toBe([])
        ->and(ScheduledTaskRun::query()->where('task_key', 'like', 'probe:%')->count())->toBe(0);
});

it('refuses a key that two scheduled entries share', function () {
    ($this->probeTask)('probe:twin');
    ($this->probeTask)('probe:twin');

    $this->artisan(ScheduleRunTask::class, ['task' => 'probe:twin'])
        ->expectsOutputToContain('2 scheduled entries have the key [probe:twin]')
        ->assertExitCode(ScheduleRunTask::INVALID);

    expect($this->probeRuns)->toBe([])
        ->and(ScheduledTaskRun::query()->whereTask('probe:twin')->count())->toBe(0);
});

it('skips, records Skipped and exits FAILURE while the scheduler is paused', function () {
    ($this->probeTask)('probe:paused');
    Cache::put('illuminate:schedule:paused', true, 60);

    $this->artisan(ScheduleRunTask::class, ['task' => 'probe:paused'])
        ->expectsOutputToContain('scheduler is paused')
        ->expectsOutputToContain('schedule:resume')
        ->assertFailed();

    expect($this->probeRuns)->toBe([])
        ->and(ScheduledTaskRun::query()->whereTask('probe:paused')->sole()->status)->toBe(ScheduledTaskRunStatus::Skipped);
});

it('runs, also while paused, a task the schedule keeps running while paused', function () {
    ($this->probeTask)('probe:always')->evenWhenPaused();
    Cache::put('illuminate:schedule:paused', true, 60);

    $this->artisan(ScheduleRunTask::class, ['task' => 'probe:always'])->assertSuccessful();

    expect($this->probeRuns)->toBe(['probe:always'])
        ->and(ScheduledTaskRun::query()->whereTask('probe:always')->sole()->status)->toBe(ScheduledTaskRunStatus::Completed);
});

it('skips and records Skipped when the task has conditions that are not met', function () {
    ($this->probeTask)('probe:conditional')->when(fn (): bool => false);

    $this->artisan(ScheduleRunTask::class, ['task' => 'probe:conditional'])
        ->expectsOutputToContain('conditions are not met')
        ->assertFailed();

    expect($this->probeRuns)->toBe([])
        ->and(ScheduledTaskRun::query()->whereTask('probe:conditional')->sole()->status)->toBe(ScheduledTaskRunStatus::Skipped);
});

it('skips and records Skipped while the task\'s previous occurrence is still running', function () {
    $event = ($this->probeTask)('probe:overlap')->withoutOverlapping();

    // The mutex of an occurrence that is still running.
    $event->mutex->create($event);
    $this->claims[] = fn () => $event->mutex->forget($event);

    $this->artisan(ScheduleRunTask::class, ['task' => 'probe:overlap'])
        ->expectsOutputToContain('still running')
        ->assertFailed();

    expect($this->probeRuns)->toBe([])
        ->and(ScheduledTaskRun::query()->whereTask('probe:overlap')->sole()->status)->toBe(ScheduledTaskRunStatus::Skipped);
});

it('skips and records Skipped when the previous occurrence starts between the check and the run', function () {
    // Guarded, but without the framework's skip filter: the check passes,
    // and the previous occurrence takes the mutex while the conditions are
    // evaluated — Event::run() then refuses, and that refusal is the run's.
    $event = ($this->probeTask)('probe:overlap-race');
    $event->withoutOverlapping = true;
    $event->when(function () use ($event): bool {
        $event->mutex->create($event);

        return true;
    });
    $this->claims[] = fn () => $event->mutex->forget($event);

    $this->artisan(ScheduleRunTask::class, ['task' => 'probe:overlap-race'])
        ->expectsOutputToContain('was skipped: its previous occurrence is still running')
        ->assertFailed();

    expect($this->probeRuns)->toBe([])
        ->and(ScheduledTaskRun::query()->whereTask('probe:overlap-race')->sole()->status)->toBe(ScheduledTaskRunStatus::Skipped);
});

it('skips and records Skipped when a scheduler tick has already started the task this minute', function () {
    $event = ($this->probeTask)('probe:one-server')->onOneServer();

    // The minute's onOneServer claim, taken the way schedule:run takes it.
    $claim = now()->format('Hi');
    app(CacheSchedulingMutex::class)->create($event, now());
    $this->claims[] = fn () => Cache::forget($event->mutexName().$claim);

    $this->artisan(ScheduleRunTask::class, ['task' => 'probe:one-server'])
        ->expectsOutputToContain('already started it this minute')
        ->assertFailed();

    expect($this->probeRuns)->toBe([])
        ->and(ScheduledTaskRun::query()->whereTask('probe:one-server')->sole()->status)->toBe(ScheduledTaskRunStatus::Skipped);
});

it('runs a real scheduled command and records its outcome under its key', function (string $command, ScheduledTaskRunStatus $status, int $exitCode, ?string $error) {
    app(Schedule::class)->command($command);

    $this->artisan(ScheduleRunTask::class, ['task' => $command])
        ->assertExitCode($exitCode);

    $run = ScheduledTaskRun::query()->whereTask($command)->sole();

    expect($run->status)->toBe($status)
        ->and($run->error)->toBe($error)
        ->and($run->runtime_ms)->toBeInt()
        ->and($run->finished_at)->not->toBeNull();
})->with([
    'exits 0' => ['list --raw', ScheduledTaskRunStatus::Completed, 0, null],
    // Options are part of a task's key; an unknown one fails before anything runs.
    'exits 1' => ['schedule:health-check --no-such-option', ScheduledTaskRunStatus::Failed, 1, 'Foreground command exited with code 1.'],
]);

it('starts a background task as the scheduler does, leaving its run open for schedule:finish', function () {
    // A background command entry that spawns nothing: what is under test
    // is this command's dispatch, and Event::run() owns the spawn. A real
    // one would report its exit from a process outside this test's
    // transaction, through schedule:finish, and commit into the shared
    // database.
    $event = new class(app()->make(CacheEventMutex::class), Application::formatCommandString('probe:in-background')) extends Event
    {
        protected function execute($container)
        {
            return 0;
        }
    };
    $event->runInBackground();

    // The schedule has no public add(): append the entry as its own
    // builders do.
    $schedule = app(Schedule::class);
    Closure::bind(function (Event $event): void {
        $this->events[] = $event;
    }, $schedule, Schedule::class)($event);

    $this->artisan(ScheduleRunTask::class, ['task' => 'probe:in-background'])
        ->expectsOutputToContain('in the background')
        ->assertSuccessful();

    $run = ScheduledTaskRun::query()->whereTask('probe:in-background')->sole();

    expect($run->status)->toBe(ScheduledTaskRunStatus::Running)
        ->and($run->finished_at)->toBeNull();
});
