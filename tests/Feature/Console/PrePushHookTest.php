<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| The pre-push hook, as git runs it
|--------------------------------------------------------------------------
|
| composer installs a copy of scripts/git/pre-push.sh into .git/hooks. That
| copy is what every push runs, so nothing in it may depend on the source
| file's own directory. On 2026-12-21 a copy installed from the source
| looked for scripts/run-with-deadline.sh relative to itself, found nothing
| in .git/, and every push was blocked as "Test suite failed".
*/

it('finds the deadline wrapper from the repository root, wherever git runs the hook from', function () {
    $hook = (string) file_get_contents(base_path('scripts/git/pre-push.sh'));
    $assignment = collect(explode("\n", $hook))->first(fn (string $line): bool => str_starts_with($line, 'deadline_script='));

    expect($assignment)->not->toBeNull('the hook no longer names the deadline wrapper');

    // A stand-in for .git/hooks/pre-push: the hook's text, outside scripts/.
    $installed = sys_get_temp_dir().'/prepush-hook-'.Str::lower(Str::random(6)).'/pre-push';
    File::ensureDirectoryExists(dirname($installed));
    File::put($installed, $hook);

    try {
        // Run the hook's own line, with $0 as the installed copy and the
        // working directory as the repository, the way git runs it.
        $resolved = (new Process(
            ['bash', '-c', 'cd "$1" && eval "$2" && printf %s "$deadline_script"', 'bash', base_path(), (string) $assignment],
            base_path(),
        ))
            ->mustRun()
            ->getOutput();
    } finally {
        File::deleteDirectory(dirname($installed));
    }

    expect($resolved)->toBe(base_path('scripts/run-with-deadline.sh'))
        ->and(file_exists($resolved))->toBeTrue();
});
