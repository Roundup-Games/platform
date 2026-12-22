<?php

namespace App\Services;

use App\Exceptions\BggApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BggClient
{
    /**
     * Waits before trying a rate-limited request again, in seconds. Waits
     * come out of the request's own retry budget (maxRetries), so a request
     * that has already been retried twice has nothing left to wait with.
     *
     * @var list<int>
     */
    private const RATE_LIMIT_BACKOFF_SECONDS = [30, 60];

    /**
     * The longest wait BGG may ask for before the client stops asking: past
     * this, the request is refused at once rather than held.
     */
    private const RATE_LIMIT_WAIT_CEILING_SECONDS = 120;

    /**
     * The widest spacing a rate limit can impose on the requests after it.
     */
    private const WIDEST_SPACING_SECONDS = 16;

    private string $baseUrl;

    private ?string $token;

    private int $rateLimitSeconds;

    private int $maxRetries;

    private int $retrySleepSeconds;

    /** @var \Closure(float): void */
    private \Closure $sleep;

    /**
     * Microtime before which no request is sent. Every response sets it and
     * every request reads it, which is what holds one request a spacing away
     * from the last. Until 2026-12-21 it was a local of request(), reset to
     * nothing by every call: the spacing held only between retries of one
     * request, and the weekly sync left 41 requests in 28 seconds before BGG
     * cut it off.
     */
    private ?float $nextRequestAt = null;

    public function __construct(
        ?string $baseUrl = null,
        ?string $token = null,
        ?int $rateLimitSeconds = null,
        int $maxRetries = 3,
        int $retrySleepSeconds = 5,
        ?\Closure $sleep = null,
    ) {
        $baseUrl = is_string($baseUrl) ? $baseUrl : null;
        $token = is_string($token) ? $token : null;
        $this->baseUrl = $baseUrl ?? (is_string($url = config('services.bgg.base_url')) ? $url : '');
        $this->token = $token ?? (is_string($t = config('services.bgg.token')) ? $t : null);
        $rlConfig = config('services.bgg.rate_limit_seconds', 2);
        // env() returns strings, so is_int() always failed and the config knob was dead —
        // operators could not tune the BGG throttle. Coerce to int (non-numeric falls back to 2).
        $this->rateLimitSeconds = $rateLimitSeconds ?? (is_numeric($rlConfig) ? (int) $rlConfig : 2);
        $this->maxRetries = $maxRetries;
        $this->retrySleepSeconds = $retrySleepSeconds;
        $this->sleep = $sleep ?? static function (float $seconds): void {
            if ($seconds > 0) {
                usleep((int) ($seconds * 1_000_000));
            }
        };
    }

    /**
     * Fetch one or more board game things from the BGG XML API2.
     *
     * Handles BGG's 202 cache-miss responses with automatic retry. A rate
     * limit (HTTP 429) is waited out only when $waitForRateLimit is set —
     * for a sync that has time and would lose its remaining batches
     * otherwise. A request on a user's behalf leaves that unset and fails
     * at once rather than holding the request for a minute.
     *
     * @param  array<int, int>  $ids  One or more BGG thing IDs
     * @return string The raw XML response body
     *
     * @throws BggApiException on non-recoverable HTTP errors
     */
    public function fetchThing(array $ids, bool $waitForRateLimit = false): string
    {
        $idList = implode(',', $ids);
        $url = "{$this->baseUrl}/thing?id={$idList}&stats=1&type=boardgame,boardgameexpansion";

        return $this->request($url, $waitForRateLimit);
    }

    /**
     * Search the BGG XML API2 for board games matching a query.
     *
     * Calls /xmlapi2/search?query={query}&type=boardgame,boardgameexpansion.
     * Returns lightweight results without statistics. Handles 202 cache-miss
     * with automatic retry using the same pattern as fetchThing().
     *
     * @param  string  $query  The search query (e.g. "Catan")
     * @return string The raw XML response body
     *
     * @throws BggApiException on non-recoverable HTTP errors
     */
    public function search(string $query): string
    {
        $url = $this->baseUrl.'/search?query='.urlencode($query).'&type=boardgame,boardgameexpansion';

        return $this->request($url);
    }

    /**
     * Execute a BGG XML API2 request with rate limiting, retry, and auth.
     *
     * The single owner of the HTTP lifecycle: the spacing between requests,
     * the 202 cache-miss retry loop, rate-limit waits, auth-token injection,
     * timeout handling, and error mapping. Every attempt of a request — a
     * cache-miss retry or a rate-limit wait alike — comes out of the same
     * budget of maxRetries attempts, which bounds how long one request can
     * hold its caller. Returns the raw response body as a string -- XML
     * parsing is the parser concern, not the client.
     *
     * @throws BggApiException on non-recoverable HTTP errors
     */
    private function request(string $url, bool $waitForRateLimit = false): string
    {
        $attempt = 0;
        $rateLimitWaits = 0;

        while (true) {
            $attempt++;
            $this->pace();

            try {
                // connectTimeout bounds DNS/TCP black holes (common with BGG)
                // to 5s instead of burning the full 30s budget per attempt.
                $httpRequest = Http::timeout(30)->connectTimeout(5);

                if ($this->token !== null) {
                    $httpRequest = $httpRequest->withToken($this->token);
                }

                $response = $httpRequest->get($url);
            } catch (ConnectionException) {
                throw BggApiException::timeout($url);
            }

            $this->nextRequestAt = microtime(true) + $this->rateLimitSeconds;

            if ($response->status() === 202) {
                // BGG cache miss — retry after delay
                if ($attempt >= $this->maxRetries) {
                    throw BggApiException::requestFailed(202, $url);
                }

                $this->pause((float) $this->retrySleepSeconds);

                continue;
            }

            if ($response->status() === 401 || $response->status() === 403) {
                throw BggApiException::notAuthenticated();
            }

            if ($response->status() === 429) {
                $retryAfter = $this->retryAfterSeconds($response);

                if (! $waitForRateLimit
                    || $retryAfter > self::RATE_LIMIT_WAIT_CEILING_SECONDS
                    || $attempt >= $this->maxRetries) {
                    throw BggApiException::rateLimited($url, $retryAfter);
                }

                // BGG wants fewer requests than this client has been sending:
                // wait this one out, and hold the requests after it further
                // apart, so the next one is not refused the same way.
                $wait = min(max($retryAfter ?? 0.0, (float) self::RATE_LIMIT_BACKOFF_SECONDS[min($rateLimitWaits, count(self::RATE_LIMIT_BACKOFF_SECONDS) - 1)]), 60.0);
                $rateLimitWaits++;
                $this->rateLimitSeconds = min($this->rateLimitSeconds * 2, self::WIDEST_SPACING_SECONDS);

                Log::warning('bgg.client.rate_limited', [
                    'wait_seconds' => $wait,
                    'retry_after_seconds' => $retryAfter,
                    'spacing_seconds' => $this->rateLimitSeconds,
                ]);

                $this->pause($wait);

                continue;
            }

            if ($response->failed()) {
                throw BggApiException::requestFailed($response->status(), $url);
            }

            return $response->body();
        }
    }

    /**
     * Wait out whatever is left of the spacing that follows the previous
     * request. The first request of a client has nothing to wait for.
     */
    private function pace(): void
    {
        if ($this->nextRequestAt === null) {
            return;
        }

        $wait = $this->nextRequestAt - microtime(true);

        if ($wait > 0) {
            ($this->sleep)($wait);
        }
    }

    /**
     * Wait before trying a request again. A wait of at least the spacing
     * also discharges the spacing: the next attempt does not arrive too
     * soon, and is not held a second time on top of the wait.
     */
    private function pause(float $seconds): void
    {
        ($this->sleep)($seconds);

        if ($seconds >= $this->rateLimitSeconds) {
            $this->nextRequestAt = null;
        }
    }

    /**
     * The wait BGG named on a 429, in seconds: a Retry-After header as
     * seconds or as an HTTP date. Null when BGG named none (the header is
     * an empty string then).
     */
    private function retryAfterSeconds(Response $response): ?float
    {
        $header = $response->header('Retry-After');

        if (is_numeric($header)) {
            return max(0.0, (float) $header);
        }

        $at = $header === '' ? false : strtotime($header);

        return $at === false
            ? null
            : max(0.0, (float) $at - (float) now()->getTimestamp());
    }
}
