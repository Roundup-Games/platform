<?php

namespace App\Console\Commands;

use App\Mail\ObservabilityAlertMail;
use App\Models\AlertableError;
use App\Services\ClientErrorReport;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The daily-summary half of the log-derived alerting backbone
 * (observability 2026-11-03). One email per day listing unresolved
 * alertable_errors rows (resolved_at null) ordered by recency, grouped by
 * level in the mail view, with occurrence counts — capped at the top 50 by
 * last_seen_at so one noisy message class cannot bury the rest. At most ten
 * of those rows are browser-side errors (config: digest_rows), the most
 * recent ones, and the mail says how many more exist. Included
 * rows are watermarked (last_notified_at), so the daily cadence re-pages
 * anything that keeps recurring instead of going quiet after its first
 * page.
 *
 * Rows the scan already paged appear here too — deliberately: the digest is
 * the "what is STILL broken" view; the scan is the "what is NEW" view.
 */
class ObservabilityDigest extends Command
{
    protected $signature = 'observability:digest';

    protected $description = 'Send the daily digest email of unresolved alertable log errors, grouped by level';

    /** Digest carries at most this many rows (most recently seen first). */
    private const MAX_ROWS = 50;

    public function handle(): int
    {
        // Browser errors are filed per distinct error (ClientErrorReport), so
        // one misbehaving browser extension can add dozens of rows in a day.
        // The digest keeps a bounded share of them, the most recent first,
        // and spends the rest of its budget on everything else — otherwise
        // they would push server errors out of it.
        $clientErrors = AlertableError::query()
            ->whereNull('resolved_at')
            ->where('message', 'like', ClientErrorReport::MESSAGE_PATTERN)
            ->orderByDesc('last_seen_at')
            ->limit($clientErrorRowLimit = $this->clientErrorRowLimit())
            ->get();
        $clientErrorsOmitted = max(0,
            AlertableError::query()
                ->whereNull('resolved_at')
                ->where('message', 'like', ClientErrorReport::MESSAGE_PATTERN)
                ->count()
            - $clientErrors->count(),
        );

        $rows = AlertableError::query()
            ->whereNull('resolved_at')
            ->where('message', 'not like', ClientErrorReport::MESSAGE_PATTERN)
            ->orderByDesc('last_seen_at')
            ->limit(self::MAX_ROWS - $clientErrors->count())
            ->get()
            ->concat($clientErrors)
            ->sortByDesc('last_seen_at')
            ->values();

        if ($rows->isEmpty()) {
            $this->info('observability:digest — no unresolved alertable errors; nothing to send.');

            return self::SUCCESS;
        }

        $this->sendDigest($rows, $clientErrorsOmitted);

        $this->info(sprintf(
            'observability:digest — sent %d row(s) to the operator list.',
            $rows->count(),
        ));

        return self::SUCCESS;
    }

    /**
     * How many browser-error rows the digest carries at most
     * (config: observability.client_errors.digest_rows, within MAX_ROWS).
     */
    private function clientErrorRowLimit(): int
    {
        $rows = config('observability.client_errors.digest_rows', 10);

        return is_int($rows) && $rows >= 0 ? min($rows, self::MAX_ROWS) : 10;
    }

    /**
     * One mail, then the watermark write (duplicate-mail-on-crash beats
     * silently-missed-digest).
     *
     * @param  Collection<int, AlertableError>  $rows
     */
    private function sendDigest(Collection $rows, int $clientErrorsOmitted): void
    {
        $recipients = config('observability.ops_recipients', []);

        Mail::to(array_values(array_filter(is_array($recipients) ? $recipients : [], is_string(...))))
            ->send(new ObservabilityAlertMail(
                type: 'digest',
                rows: array_values($rows->all()),
                clientErrorsOmitted: $clientErrorsOmitted,
            ));

        AlertableError::query()
            ->whereIn('id', $rows->pluck('id')->all())
            ->update(['last_notified_at' => now()]);

        Log::info('observability.digest.sent', [
            'rows' => $rows->count(),
            'total_occurrences' => $rows->sum('occurrences'),
        ]);
    }
}
