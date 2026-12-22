<?php

namespace App\Console\Commands;

use App\Support\Scheduling\TaskIdentity;
use Illuminate\Console\Command;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\ScheduledTaskSkipReason;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use RuntimeException;
use Throwable;

/**
 * Run one scheduled task now, as the scheduler would have run it.
 *
 * Why (2026-12-22): a task's latest SCHEDULED run is what
 * schedule:health-check, the Scheduled Tasks page and the Queue Health tile
 * judge, and only the scheduler wrote those runs. Re-running a failed task
 * by hand — `php artisan bgg:weekly-sync` after BoardGameGeek had refused
 * the scheduled one — repaired the data and left the gate red for a week.
 * The framework's schedule:test is no way out either: it runs a task with
 * no scheduler events, so nothing is recorded, and it forces background
 * tasks into the foreground.
 *
 * What it promises: the run is indistinguishable from a scheduled
 * occurrence. The task's own entry from the schedule is run, under the
 * guards that protect a run, and through the scheduler's event sequence,
 * so RecordScheduledTaskRun writes the row it always writes, under the key
 * the page and the gate read. A background entry is dispatched to the
 * background as usual: its row stays Running until schedule:finish reports
 * the exit code, exactly as after a scheduler tick.
 *
 * The guards that apply are the ones protecting a run, in the scheduler's
 * order (ScheduleRunCommand::handle): a paused scheduler skips every task
 * not marked evenWhenPaused(); filtersPass() applies the entry's when/skip
 * filters, among them the one withoutOverlapping() registers, so a task
 * whose previous occurrence still runs is not started twice; onOneServer
 * keeps the claim a tick takes for the minute, so a task still starts at
 * most once a minute across every server. A skip is recorded as Skipped,
 * as a tick records it, and fails this command: what was asked for did
 * not run.
 *
 * The guards that do not apply are the ones deciding WHEN a task is due:
 * the cron expression, environments() and maintenance mode. The framework
 * checks them in isDue(), which this command replaces — the operator
 * supplies the moment, and with it the environment and the mode.
 *
 * Exit codes: 0 the task ran and exited 0, or was dispatched to the
 * background; 1 a guard skipped it, or it failed; 2 no scheduled entry has
 * the given key, or two do.
 */
class ScheduleRunTask extends Command
{
    protected $signature = 'schedule:run-task {task : The task\'s key as the Scheduled Tasks page and schedule:list show it, options included}';

    protected $description = 'Run one scheduled task now, under the scheduler\'s guards, and record its run like a scheduler run';

    public function handle(Schedule $schedule, Dispatcher $dispatcher, CacheRepository $cache, ExceptionHandler $handler): int
    {
        $key = $this->argument('task');

        /** @var list<Event> $entries */
        $entries = array_values(array_filter(
            $schedule->events(),
            fn (Event $event): bool => TaskIdentity::command($event) === $key,
        ));

        if ($entries === []) {
            $this->refuse($key, $schedule);

            return self::INVALID;
        }

        if (count($entries) > 1) {
            $this->error(sprintf(
                '%d scheduled entries have the key [%s]; they cannot be told apart, so none was run.',
                count($entries),
                $key,
            ));

            return self::INVALID;
        }

        $event = $entries[0];

        if (Schedule::$pausable && (bool) $cache->get('illuminate:schedule:paused', false) && ! $event->runsWhenPaused()) {
            $dispatcher->dispatch(new ScheduledTaskSkipped($event, ScheduledTaskSkipReason::Paused));
            $this->warn(sprintf('The scheduler is paused, so [%s] was not run. Run "php artisan schedule:resume" first.', $key));

            return self::FAILURE;
        }

        // The same test as the skip filter withoutOverlapping() registers,
        // ahead of the others so the reason given is the true one. Skipped
        // the way the scheduler skips it at filtersPass().
        if ($event->withoutOverlapping && $event->mutex->exists($event)) {
            $dispatcher->dispatch(new ScheduledTaskSkipped($event, ScheduledTaskSkipReason::ConditionNotMet));
            $this->warn(sprintf('[%s] was not run: its previous occurrence is still running (withoutOverlapping). The skip is recorded.', $key));

            return self::FAILURE;
        }

        if (! $event->filtersPass($this->laravel)) {
            $dispatcher->dispatch(new ScheduledTaskSkipped($event, ScheduledTaskSkipReason::ConditionNotMet));
            $this->warn(sprintf('[%s] was not run: its conditions are not met right now (its when/skip filters). The skip is recorded.', $key));

            return self::FAILURE;
        }

        if ($event->onOneServer && ! $schedule->serverShouldRun($event, now())) {
            $dispatcher->dispatch(new ScheduledTaskSkipped($event, ScheduledTaskSkipReason::RanOnAnotherServer));
            $this->warn(sprintf(
                '[%s] was not run: a scheduler tick on this or another server has already started it this minute (onOneServer).',
                $key,
            ));

            return self::FAILURE;
        }

        // The scheduler's own sequence (ScheduleRunCommand::runEvent).
        // RecordScheduledTaskRun keys on these events and nothing else, so
        // the row this writes is the row a tick writes.
        $dispatcher->dispatch(new ScheduledTaskStarting($event));
        $startedAt = microtime(true);
        $failure = null;

        try {
            $event->run($this->laravel);

            $dispatcher->dispatch(new ScheduledTaskFinished($event, round(microtime(true) - $startedAt, 2)));

            if ($event->exitCode !== null && $event->exitCode !== 0 && ! $event->runInBackground) {
                // The scheduler's exception, to the letter: a manual failure
                // and a scheduled one are one entry in the error register.
                throw new RuntimeException("Scheduled command [{$event->command}] failed with exit code [{$event->exitCode}].");
            }
        } catch (Throwable $e) {
            $failure = $e;

            $dispatcher->dispatch(new ScheduledTaskFailed($event, $e, round(microtime(true) - $startedAt, 2)));

            $handler->report($e);
        }

        return $this->outcome($event, $startedAt, $failure);
    }

    /**
     * Say how the run ended, and whether it succeeded. Order matters: a
     * task Event::run() skipped for overlap ran nothing, so it has neither
     * exit code nor exception — that is the mutex taken in the moment
     * between the checks above and the run; a
     * background task has no exit code yet; a non-zero exit is reported as
     * the exit, not as the exception the scheduler throws for it.
     */
    private function outcome(Event $event, float $startedAt, ?Throwable $failure): int
    {
        $key = TaskIdentity::command($event);

        if ($event->skippedBecauseOverlapping) {
            $this->warn(sprintf('[%s] was skipped: its previous occurrence is still running (withoutOverlapping). The skip is recorded.', $key));

            return self::FAILURE;
        }

        if ($event->runInBackground) {
            $this->info(sprintf('[%s] started in the background. Its run is recorded when it finishes, as after a scheduler tick.', $key));

            return self::SUCCESS;
        }

        if ($event->exitCode !== null && $event->exitCode !== 0) {
            $this->error(sprintf('[%s] exited with code %d. The failed run is recorded.', $key, $event->exitCode));

            return self::FAILURE;
        }

        if ($failure !== null) {
            $this->error(sprintf('[%s] failed: %s The failed run is recorded.', $key, $failure->getMessage()));

            return self::FAILURE;
        }

        $this->info(sprintf('[%s] ran in %ss. The run is recorded.', $key, round(microtime(true) - $startedAt, 2)));

        return self::SUCCESS;
    }

    /**
     * Name the scheduled keys that contain what was asked for. A key is a
     * task's command with its options, so a key typed without them is the
     * common miss.
     */
    private function refuse(string $key, Schedule $schedule): void
    {
        $keys = array_values(array_unique(array_map(
            fn (Event $event): string => TaskIdentity::command($event),
            $schedule->events(),
        )));

        $near = $key === '' ? [] : array_values(array_filter(
            $keys,
            fn (string $candidate): bool => str_contains(strtolower($candidate), strtolower($key)),
        ));

        $this->error(sprintf('No scheduled task has the key [%s].', $key));

        if ($near === []) {
            $this->line('Run "php artisan schedule:list" to see the scheduled tasks and their keys.');

            return;
        }

        $this->line('Did you mean:');
        $this->components->bulletList($near);
    }
}
