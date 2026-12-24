<?php

namespace App\Services\Cloudflare;

use App\Services\ContactFormGate;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cloudflare Turnstile server-side verification: the transport behind the
 * contact form's bot gate ({@see ContactFormGate}).
 *
 * The browser widget puts a `cf-turnstile-response` token on the form; this
 * class exchanges it for a siteverify verdict. It answers true only on an
 * explicit success verdict. An unreachable endpoint, a non-2xx reply and a
 * failed verdict are all false, so an outage of challenges.cloudflare.com
 * turns the form away instead of letting scripts through. The gate does not
 * call this class at all while Turnstile is off ({@see isEnabled()}).
 *
 * Keys live in services.turnstile (TURNSTILE_SITE_KEY, TURNSTILE_SECRET).
 */
final class TurnstileClient
{
    private const int TIMEOUT_SECONDS = 5;

    /**
     * Whether Turnstile is on: the switch (services.turnstile.enabled) and
     * both keys. It takes both keys because the secret is what the verdict
     * is asked with and the site key is what the widget is rendered with, so
     * a half-configured form would otherwise show no widget and refuse every
     * submission.
     */
    public function isEnabled(): bool
    {
        return filter_var(config('services.turnstile.enabled'), FILTER_VALIDATE_BOOLEAN)
            && $this->secret() !== null
            && $this->siteKey() !== null;
    }

    /** The public site key the widget is rendered with, or null when unset. */
    public function siteKey(): ?string
    {
        $siteKey = config('services.turnstile.site_key');

        return is_string($siteKey) && $siteKey !== '' ? $siteKey : null;
    }

    /**
     * Verify a widget token. True only on an explicit success verdict.
     */
    public function verify(?string $token, ?string $remoteIp = null): bool
    {
        $secret = $this->secret();

        if ($secret === null || $token === null || trim($token) === '') {
            return false;
        }

        $verifyUrl = config('services.turnstile.verify_url');
        $verifyUrl = is_string($verifyUrl) && $verifyUrl !== ''
            ? $verifyUrl
            : 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

        $payload = ['secret' => $secret, 'response' => trim($token)];

        if (is_string($remoteIp) && $remoteIp !== '') {
            $payload['remoteip'] = $remoteIp;
        }

        try {
            $response = Http::asForm()
                ->timeout(self::TIMEOUT_SECONDS)
                ->post($verifyUrl, $payload);
        } catch (ConnectionException $error) {
            Log::warning('turnstile.siteverify_unreachable', ['error' => $error->getMessage()]);

            return false;
        }

        if (! $response->successful()) {
            Log::warning('turnstile.siteverify_error', ['status' => $response->status()]);

            return false;
        }

        /** @var array{success?: mixed, 'error-codes'?: mixed} $body */
        $body = $response->json() ?? [];

        if (($body['success'] ?? null) !== true) {
            Log::info('turnstile.verification_failed', [
                'error_codes' => is_array($body['error-codes'] ?? null)
                    ? array_map(fn (mixed $code): string => is_scalar($code) ? (string) $code : 'non-scalar', $body['error-codes'])
                    : [$body['error-codes'] ?? 'unknown'],
            ]);

            return false;
        }

        return true;
    }

    private function secret(): ?string
    {
        $secret = config('services.turnstile.secret');

        return is_string($secret) && $secret !== '' ? $secret : null;
    }
}
