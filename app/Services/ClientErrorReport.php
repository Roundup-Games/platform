<?php

namespace App\Services;

/**
 * One report from the browser's runtime-error beacon, reduced to what the
 * error register needs: a message that decides which row it counts towards,
 * and the context of the sighting.
 *
 * The register keys a row by its message text. Until 2026-12-06 every
 * browser error shared the single message "js.runtime_error": 130
 * occurrences in four weeks collapsed into one row that remembered only the
 * first report ever seen. Each distinct error now carries its own message,
 * formed from its text with the parts that vary between sightings taken out.
 *
 * What is not the application's error is not filed at all: a device that
 * refuses or cannot deliver a position, and scripts injected by browser
 * extensions. Both are listed in config/observability.php.
 */
final class ClientErrorReport
{
    public const LOG_PREFIX = 'js.runtime_error';

    /** SQL LIKE pattern matching the register rows that came from the beacon. */
    public const MESSAGE_PATTERN = self::LOG_PREFIX.' %';

    private const MAX_FINGERPRINT_LENGTH = 160;

    /**
     * @param  array<string, mixed>  $context
     */
    private function __construct(
        public readonly string $message,
        public readonly array $context,
    ) {}

    /**
     * @param  array<string, mixed>  $report  The validated beacon payload.
     * @param  string  $ipHash  One-way hash of the reporting address.
     */
    public static function fromReport(array $report, string $ipHash): ?self
    {
        $message = trim(is_string($report['message'] ?? null) ? $report['message'] : '');
        $file = is_string($report['file'] ?? null) ? $report['file'] : '';

        if ($message === '' || self::isIgnored($message, $file)) {
            return null;
        }

        return new self(self::LOG_PREFIX.' '.self::fingerprint($message), [...$report, 'ip_hash' => $ipHash]);
    }

    public static function isClientError(string $message): bool
    {
        return str_starts_with($message, self::LOG_PREFIX.' ');
    }

    /**
     * The error text with what varies between sightings taken out: ids,
     * numbers, long quoted values. Two reports with the same fingerprint
     * count towards one register row.
     */
    public static function fingerprint(string $message): string
    {
        $fingerprint = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', '<id>', $message) ?? $message;
        $fingerprint = preg_replace('/"[^"]{24,}"/', '"…"', $fingerprint) ?? $fingerprint;
        $fingerprint = preg_replace('/\d+/', '#', $fingerprint) ?? $fingerprint;
        $fingerprint = preg_replace('/\s+/', ' ', $fingerprint) ?? $fingerprint;

        return mb_substr(trim($fingerprint), 0, self::MAX_FINGERPRINT_LENGTH);
    }

    private static function isIgnored(string $message, string $file): bool
    {
        $ignoredMessages = config('observability.client_errors.ignored_messages', []);
        $ignoredFilePrefixes = config('observability.client_errors.ignored_file_prefixes', []);

        if (! is_array($ignoredMessages) || ! is_array($ignoredFilePrefixes)) {
            return false;
        }

        foreach ($ignoredMessages as $ignored) {
            if (is_string($ignored) && str_starts_with($message, $ignored)) {
                return true;
            }
        }

        foreach ($ignoredFilePrefixes as $prefix) {
            if (is_string($prefix) && str_starts_with($file, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
