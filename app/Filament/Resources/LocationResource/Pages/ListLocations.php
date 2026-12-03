<?php

namespace App\Filament\Resources\LocationResource\Pages;

use App\Filament\Resources\LocationResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

class ListLocations extends ListRecords
{
    protected static string $resource = LocationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // A look at the orphan prune (D361), never a run: this calls
            // locations:prune-orphans with --dry-run and shows what the
            // nightly 04:10 job would delete. The flag is fixed here and
            // never taken from the request; the destructive run has no
            // button — it is the scheduler's.
            Action::make('pruneOrphansDryRun')
                ->label('Prune orphans (dry-run)')
                ->icon(Heroicon::OutlinedDocumentText)
                ->color('gray')
                ->action(function (): void {
                    $exitCode = Artisan::call('locations:prune-orphans', ['--dry-run' => true]);
                    $output = trim(Artisan::output());

                    Log::info('Location orphan prune dry-run via admin panel', [
                        'exit_code' => $exitCode,
                        'requested_by' => auth()->id(),
                    ]);

                    if ($exitCode !== 0) {
                        Notification::make()
                            ->title('Prune dry-run failed')
                            ->body($output !== '' ? e($output) : "The command exited with code {$exitCode}.")
                            ->danger()
                            ->send();

                        return;
                    }

                    // The body renders as sanitized HTML: each line is escaped
                    // and kept on its own line, so a place's name stays text.
                    $lines = array_values(array_filter(
                        explode("\n", $output),
                        fn (string $line): bool => trim($line) !== '',
                    ));

                    Notification::make()
                        ->title('Prune dry-run — nothing was deleted')
                        ->body(implode('<br>', array_map(
                            fn (string $line): string => e(trim($line)),
                            $lines,
                        )))
                        ->info()
                        ->send();
                }),
        ];
    }
}
