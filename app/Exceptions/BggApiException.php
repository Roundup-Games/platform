<?php

namespace App\Exceptions;

class BggApiException extends \RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }

    public static function requestFailed(int $statusCode, string $url): self
    {
        return new self("BGG API request failed with status {$statusCode} for URL: {$url}", $statusCode);
    }

    /**
     * BGG refused the request as too many, and the client is not waiting it
     * out: the caller did not ask it to, the wait BGG named is past the
     * client's ceiling, or the client already waited twice.
     */
    public static function rateLimited(string $url, ?float $retryAfter): self
    {
        $asked = $retryAfter === null
            ? ''
            : sprintf('; BGG asked for a wait of %s', $retryAfter === floor($retryAfter) ? (string) (int) $retryAfter : (string) $retryAfter).' seconds';

        return new self("BGG API rate limited this request (HTTP 429){$asked} for URL: {$url}", 429);
    }

    public static function timeout(string $url): self
    {
        return new self("BGG API request timed out for URL: {$url}");
    }

    public static function notAuthenticated(): self
    {
        return new self('BGG API authentication failed. Check BGG_API_TOKEN configuration.');
    }

    /**
     * Whether BGG refused this request as too many — as opposed to failing
     * it. A sync answers a rate limit by stopping: asking again with the
     * next batch would only be refused the same way.
     */
    public function isRateLimited(): bool
    {
        return $this->status === 429;
    }
}
